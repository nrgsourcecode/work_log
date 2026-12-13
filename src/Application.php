<?php

declare(strict_types=1);

namespace WorkLog;

use WorkLog\Accessibility\AccessibilityBus;
use WorkLog\Accessibility\AddUserDialogGuard;
use WorkLog\BootHistory\BootChain;
use WorkLog\BootHistory\BootHistoryAudit;
use WorkLog\BootHistory\BootHistoryWatch;
use WorkLog\BootHistory\BootRecorder;
use WorkLog\BootHistory\BootRepository;
use WorkLog\BootHistory\BootSignature;
use WorkLog\BootHistory\FirmwareTimer;
use WorkLog\BootHistory\JournalBoots;
use WorkLog\BootHistory\FirstBootOfDay;
use WorkLog\Chrome\BridgeRequestHandler;
use WorkLog\Chrome\BridgeServer;
use WorkLog\Chrome\ExtensionWatch;
use WorkLog\Chrome\TabStateStore;
use WorkLog\Config\SettingsFile;
use WorkLog\Database\Database;
use WorkLog\Desktop\IdleMonitor;
use WorkLog\Desktop\Notifier;
use WorkLog\Desktop\ShellTheme;
use WorkLog\Desktop\WindowList;
use WorkLog\Logging\ErrorReporter;
use WorkLog\Logging\Logger;
use RuntimeException;
use WorkLog\Report\RebootHistory;
use WorkLog\Report\SiteBlockerStatus;
use WorkLog\SiteBlocker\ChromePolicy;
use WorkLog\SiteBlocker\CoolingOff;
use WorkLog\SiteBlocker\FirefoxPolicy;
use WorkLog\SiteBlocker\Firewall;
use WorkLog\SiteBlocker\HostsFile;
use WorkLog\SiteBlocker\SiteBlocker;
use WorkLog\SiteBlocker\StagedUpdate;
use WorkLog\SiteBlocker\TrustedClock;
use WorkLog\System\CommandRunner;
use WorkLog\System\JsonFile;
use WorkLog\System\ProcessList;
use WorkLog\System\RootService;
use WorkLog\System\ShellCommandRunner;
use WorkLog\System\ShutdownGuard;
use WorkLog\System\SystemClock;
use WorkLog\System\TamperProtection;
use WorkLog\Tracking\ActiveWindowResolver;
use WorkLog\Tracking\ActivityLogRepository;
use WorkLog\Tracking\ActivityTracker;
use WorkLog\Tracking\ApplicationRepository;
use WorkLog\Tracking\Handler\ChromeHandler;
use WorkLog\Tracking\Handler\CodeHandler;
use WorkLog\Tracking\Handler\DbeaverHandler;
use WorkLog\Tracking\PatternRepository;
use WorkLog\Tracking\Stopwatch;
use WorkLog\Tracking\WindowDetailRepository;
use WorkLog\Upwork\UpworkReminder;
use WorkLog\Upwork\UpworkTimer;

/**
 * Builds the objects the entry scripts need - the one place where the classes are wired together.
 *
 * The installed site blocker service, which runs as root, sets these environment variables (see setup/site-blocker.service):
 * - WORK_LOG_INSTALL_DIR: the root-owned copy of the code, with current/ and pending/ versions
 * - WORK_LOG_STATE_DIR: the service's state, readable by anyone but the boot history's secret key
 * - WORK_LOG_SETTINGS: the settings file, by default settings.json next to the code
 * - WORK_LOG_LOG_FILE: the log file, by default work-log.txt next to the code
 */
final class Application
{
    private const DEFAULT_STATE_DIR = '/var/lib/work-log';
    private const SITE_BLOCKER_UNIT = '/etc/systemd/system/site-blocker.service';

    private ?SettingsFile $settingsFile = null;
    private ?CommandRunner $shell = null;
    private ?Logger $logger = null;
    private ?ErrorReporter $errors = null;

    /**
     * @param array<string, string> $environment
     */
    public function __construct(private readonly string $rootPath, private readonly array $environment = [])
    {
    }

    public function activityTracker(): ActivityTracker
    {
        $shell = $this->shell();
        $errors = $this->errors();
        $database = Database::mysql($this->settingsFile());

        $activeWindows = new ActiveWindowResolver(
            new WindowList($shell, $errors),
            new IdleMonitor($shell, $errors),
            new ProcessList($shell),
            new ApplicationRepository($database),
            new PatternRepository($database),
            new AddUserDialogGuard(new AccessibilityBus($shell), $shell),
            [new DbeaverHandler(), $this->chromeHandler(), new CodeHandler()],
            $errors,
        );

        return new ActivityTracker(
            $this->settingsFile(),
            new TamperProtection($shell),
            $activeWindows,
            new WindowDetailRepository($database),
            new ActivityLogRepository($database),
            new UpworkReminder(new UpworkTimer($shell), new ShellTheme($shell), new Notifier($shell)),
            new BootHistoryWatch($this->bootHistoryAudit($database), new SystemClock($shell), new Notifier($shell)),
            $database,
            $errors,
            new Stopwatch(),
        );
    }

    public function chromeBridgeServer(): BridgeServer
    {
        return new BridgeServer(
            $this->shell(),
            $this->chromeExtensionPath() . '/config.json',
            $this->rootPath . '/public'
        );
    }

    public function chromeBridgeRequestHandler(): BridgeRequestHandler
    {
        return new BridgeRequestHandler($this->tabStateStore());
    }

    public function rootService(): RootService
    {
        return new RootService($this->siteBlocker(), $this->bootRecorder(), $this->logger());
    }

    public function siteBlocker(): SiteBlocker
    {
        $installPath = $this->requiredPath('WORK_LOG_INSTALL_DIR');
        $statePath = $this->requiredPath('WORK_LOG_STATE_DIR');
        $delay = SiteBlocker::UNBLOCK_DELAY_SECONDS;

        return new SiteBlocker(
            $this->settingsFile(),
            new TrustedClock(new JsonFile("$statePath/clock.json"), new SystemClock($this->shell())),
            new CoolingOff(new JsonFile("$statePath/blocked.json"), $delay),
            [new HostsFile(), new ChromePolicy(), new FirefoxPolicy(), new Firewall($this->shell(), "$statePath/firewall.nft")],
            new StagedUpdate($this->shell(), new JsonFile("$statePath/update.json"), $installPath, $delay, self::SITE_BLOCKER_UNIT),
            $this->logger(),
        );
    }

    public function siteBlockerStatus(): SiteBlockerStatus
    {
        return new SiteBlockerStatus($this->environment['WORK_LOG_STATE_DIR'] ?? self::DEFAULT_STATE_DIR, SiteBlocker::UNBLOCK_DELAY_SECONDS);
    }

    public function bootRecorder(): BootRecorder
    {
        $statePath = $this->requiredPath('WORK_LOG_STATE_DIR');
        $repository = new BootRepository(Database::mysql($this->settingsFile()));

        return new BootRecorder(
            new SystemClock($this->shell()),
            new FirmwareTimer(),
            new JournalBoots($this->shell()),
            $repository,
            new BootChain($repository, $this->bootSignature($statePath), new JsonFile("$statePath/boot-history.json")),
            new FirstBootOfDay(),
            $this->logger(),
        );
    }

    public function rebootHistory(): RebootHistory
    {
        $database = Database::mysql($this->settingsFile());

        return new RebootHistory(new BootRepository($database), $this->bootHistoryAudit($database), new FirstBootOfDay());
    }

    /**
     * Only reads: the public key and the service's copy of the last row are readable by anyone.
     */
    private function bootHistoryAudit(Database $database): BootHistoryAudit
    {
        $statePath = $this->environment['WORK_LOG_STATE_DIR'] ?? self::DEFAULT_STATE_DIR;

        return new BootHistoryAudit(
            new BootRepository($database),
            $this->bootSignature($statePath),
            new JsonFile("$statePath/boot-history.json"),
            new JournalBoots($this->shell()),
            new SystemClock($this->shell()),
            new FirstBootOfDay(),
        );
    }

    public function shutdownGuard(): ShutdownGuard
    {
        return new ShutdownGuard($this->shell(), $this->logger());
    }

    private function settingsFile(): SettingsFile
    {
        return $this->settingsFile ??= new SettingsFile($this->environment['WORK_LOG_SETTINGS'] ?? $this->rootPath . '/settings.json');
    }

    /**
     * The secret key only root can read; the public keys anyone can.
     */
    private function bootSignature(string $statePath): BootSignature
    {
        return new BootSignature("$statePath/boot-history.key", "$statePath/boot-history.pub");
    }

    private function shell(): CommandRunner
    {
        return $this->shell ??= new ShellCommandRunner();
    }

    private function logger(): Logger
    {
        return $this->logger ??= new Logger($this->settingsFile(), $this->environment['WORK_LOG_LOG_FILE'] ?? $this->rootPath . '/work-log.txt');
    }

    /**
     * The root service only runs from the installed copy, which tells it where things are.
     */
    private function requiredPath(string $variable): string
    {
        $path = rtrim($this->environment[$variable] ?? '', '/');
        if (!str_starts_with($path, '/')) {
            throw new RuntimeException("$variable is not set: the site blocker only runs as the service installed by setup/install-site-blocker-service.sh");
        }

        return $path;
    }

    private function errors(): ErrorReporter
    {
        return $this->errors ??= new ErrorReporter($this->logger(), new Notifier($this->shell()));
    }

    private function tabStateStore(): TabStateStore
    {
        return new TabStateStore(sys_get_temp_dir() . '/work-log-chrome-tab.json');
    }

    private function chromeHandler(): ChromeHandler
    {
        $tabs = $this->tabStateStore();
        $shell = $this->shell();

        return new ChromeHandler($tabs, new ExtensionWatch(new SystemClock($shell), new Notifier($shell), $this->chromeExtensionPath()));
    }

    private function chromeExtensionPath(): string
    {
        return $this->rootPath . '/setup/chrome-extension';
    }
}
