<?php

declare(strict_types=1);

namespace WorkLog;

use WorkLog\Accessibility\AccessibilityBus;
use WorkLog\Accessibility\AddUserDialogGuard;
use WorkLog\BootHistory\BootArchive;
use WorkLog\BootHistory\BootChain;
use WorkLog\BootHistory\BootHistoryAudit;
use WorkLog\BootHistory\BootHistoryWatch;
use WorkLog\BootHistory\BootRecorder;
use WorkLog\BootHistory\BootRepository;
use WorkLog\BootHistory\BootSignature;
use WorkLog\BootHistory\BootTimestamper;
use WorkLog\BootHistory\BootTimestamps;
use WorkLog\BootHistory\BootTableMove;
use WorkLog\BootHistory\FirmwareTimer;
use WorkLog\BootHistory\JournalBoots;
use WorkLog\BootHistory\FirstBootOfDay;
use WorkLog\BootHistory\TimestampAuthority;
use WorkLog\BootHistory\TimestampVerifier;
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
use WorkLog\Screenshots\LimitsPage;
use WorkLog\Screenshots\ScreenshotCamera;
use WorkLog\Screenshots\ScreenshotStore;
use WorkLog\Screenshots\ScreenshotTaker;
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
use WorkLog\System\TestRun;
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
 *
 * work-log-test.php sets WORK_LOG_TEST=1, for the test mode (see TestRun); its page server inherits it.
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
        $database = $this->mysql();
        $installed = !$this->testMode();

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
            $installed ? new TamperProtection($shell) : null,
            $activeWindows,
            new WindowDetailRepository($database),
            new ActivityLogRepository($database),
            $installed ? new UpworkReminder(new UpworkTimer($shell), new ShellTheme($shell), new Notifier($shell)) : null,
            $installed ? new BootHistoryWatch(
                $this->bootHistoryAudit($this->bootRepository()),
                new SystemClock($shell),
                new Notifier($shell),
                new JsonFile($this->dataDirectory() . '/boot-history-notified.json'),
            ) : null,
            new ScreenshotTaker($this->screenshotCamera(), $this->screenshotStore(), $errors),
            $database,
            $errors,
            new Stopwatch(),
        );
    }

    public function chromeBridgeServer(): BridgeServer
    {
        $config = json_decode((string) file_get_contents($this->chromeExtensionPath() . '/config.json'), true);
        $port = $this->testMode() ? TestRun::PORT : (int) $config['server']['port'];

        return new BridgeServer($this->shell(), $port, $this->rootPath . '/public');
    }

    /**
     * Only from work-log-test.php, which sets WORK_LOG_TEST=1.
     */
    public function testRun(): TestRun
    {
        if (!$this->testMode()) {
            throw new RuntimeException('The test mode runs from php work-log-test.php');
        }

        return new TestRun($this->settingsFile(), $this->chromeBridgeServer(), $this->activityTracker(...));
    }

    public function screenshotsPage(): LimitsPage
    {
        return new LimitsPage($this->settingsFile(), $this->screenshotStore(), $this->screenshotCamera());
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
        return new SiteBlockerStatus($this->statePath(), SiteBlocker::UNBLOCK_DELAY_SECONDS);
    }

    public function bootRecorder(): BootRecorder
    {
        $statePath = $this->requiredPath('WORK_LOG_STATE_DIR');
        $path = self::bootHistoryFile($statePath);
        $sqlite = Database::sqlite($path, true);
        $repository = new BootRepository($sqlite);
        $chainState = new JsonFile("$statePath/boot-history.json");

        return new BootRecorder(
            new SystemClock($this->shell()),
            new FirmwareTimer(),
            $this->journalBoots($statePath),
            $repository,
            new BootTableMove($path, $sqlite, fn (): Database => $this->mysql(), $chainState),
            new BootChain($repository, $this->bootSignature($statePath), $chainState),
            new BootTimestamper($this->bootTimestamps($statePath), self::timestampAuthorities(), new TimestampVerifier(), new SystemClock($this->shell())),
            new FirstBootOfDay(),
            $this->logger(),
        );
    }

    public function rebootHistory(): RebootHistory
    {
        $repository = $this->bootRepository();

        return new RebootHistory($repository, $this->bootHistoryAudit($repository), new FirstBootOfDay());
    }

    /**
     * Only reads: the public key and the service's copy of the last row are readable by anyone.
     */
    private function bootHistoryAudit(BootRepository $repository): BootHistoryAudit
    {
        $statePath = $this->statePath();

        return new BootHistoryAudit(
            $repository,
            $this->bootSignature($statePath),
            new JsonFile("$statePath/boot-history.json"),
            $this->journalBoots($statePath),
            $this->bootArchive($statePath),
            $this->bootTimestamps($statePath),
            new SystemClock($this->shell()),
            new FirstBootOfDay(),
        );
    }

    public function shutdownGuard(): ShutdownGuard
    {
        return new ShutdownGuard($this->shell(), $this->logger());
    }

    private function screenshotCamera(): ScreenshotCamera
    {
        $runtimeDirectory = $this->environment['XDG_RUNTIME_DIR'] ?? '/run/user/' . posix_getuid();

        return new ScreenshotCamera($this->shell(), $runtimeDirectory);
    }

    /**
     * In settings.json's screenshots.directory, or in your data folder: not in the project folder, which is under
     * /var/www, where a web server could serve it. The test mode always keeps its own, which its limits prune.
     */
    private function screenshotStore(): ScreenshotStore
    {
        if ($this->testMode()) {
            return new ScreenshotStore($this->dataDirectory() . '/screenshots');
        }

        return new ScreenshotStore($this->settingsFile()->load()->screenshotDirectory() ?? $this->dataDirectory() . '/screenshots');
    }

    /**
     * The work log's folder in your data folder (~/.local/share/work-log), and the test mode's own beside it.
     */
    private function dataDirectory(): string
    {
        $dataHome = $this->environment['XDG_DATA_HOME'] ?? ($this->environment['HOME'] ?? '') . '/.local/share';

        return $dataHome . ($this->testMode() ? '/work-log-test' : '/work-log');
    }

    /**
     * In the test mode, only a test database: see TestRun.
     */
    private function mysql(): Database
    {
        return Database::mysql($this->settingsFile(), $this->testMode());
    }

    private function testMode(): bool
    {
        return ($this->environment['WORK_LOG_TEST'] ?? '') === '1';
    }

    private function settingsFile(): SettingsFile
    {
        return $this->settingsFile ??= new SettingsFile($this->environment['WORK_LOG_SETTINGS'] ?? $this->rootPath . '/settings.json');
    }

    /**
     * The boots table, read as yourself. Until the root service has moved it out of MySQL - in the 72 hours before a
     * new version takes over - it is read there.
     */
    private function bootRepository(): BootRepository
    {
        $path = self::bootHistoryFile($this->statePath());

        return new BootRepository(BootTableMove::moved($path) ? Database::sqlite($path, false) : $this->mysql());
    }

    /**
     * The boots table and the boot archive, in the service's state directory: only root can write it, anyone can read it.
     */
    private static function bootHistoryFile(string $statePath): string
    {
        return "$statePath/boot-history.sqlite";
    }

    private function journalBoots(string $statePath): JournalBoots
    {
        return new JournalBoots($this->shell(), $this->bootAnalyzer(), $this->bootArchive($statePath));
    }

    private function bootArchive(string $statePath): BootArchive
    {
        return new BootArchive(self::bootHistoryFile($statePath), $this->bootSignature($statePath));
    }

    private function bootTimestamps(string $statePath): BootTimestamps
    {
        return new BootTimestamps(self::bootHistoryFile($statePath), new TimestampVerifier());
    }

    /**
     * Asked in this order, until one grants a timestamp. Each one's certificate must be in
     * TimestampVerifier::PINNED_ROOTS. They see a hash of the row, which says nothing about it, and the address the
     * request comes from, when - about when the machine was turned on.
     *
     * @return list<TimestampAuthority>
     */
    private static function timestampAuthorities(): array
    {
        return [
            new TimestampAuthority('DigiCert', 'http://timestamp.digicert.com'),
            new TimestampAuthority('FreeTSA', 'https://freetsa.org/tsr'),
            new TimestampAuthority('Sectigo', 'http://timestamp.sectigo.com'),
        ];
    }

    /**
     * The installed, root-owned copy of the code has the boot analyzer in bin/ (see setup/install-site-blocker-service.sh);
     * the project folder has it where cargo builds it.
     */
    private function bootAnalyzer(): string
    {
        $installed = $this->rootPath . '/bin/boot-analyzer';

        return is_file($installed) ? $installed : $this->rootPath . '/tools/boot-analyzer/target/release/boot-analyzer';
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
     * The root service's state: readable by anyone but the boot history's secret key.
     */
    private function statePath(): string
    {
        return $this->environment['WORK_LOG_STATE_DIR'] ?? self::DEFAULT_STATE_DIR;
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
        $title = $this->testMode() ? 'Work log test: an error occurred' : 'An error occurred';

        return $this->errors ??= new ErrorReporter($this->logger(), new Notifier($this->shell()), $title);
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
