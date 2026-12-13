// Takes a screenshot of the focused window for the work log (src/Screenshots/ScreenshotCamera.php). On Wayland,
// GNOME Shell takes screenshots only for itself and the programs it trusts, so the work log asks this extension,
// which runs inside the shell, the way it asks the Window Calls extension for the window list.
//
// Any program running as you, outside a sandbox, can ask it too, as it can ask Window Calls for every window's
// title. Flatpak and Snap apps cannot reach it.

import Gio from 'gi://Gio';
import GLib from 'gi://GLib';
import Shell from 'gi://Shell';
import * as Main from 'resource:///org/gnome/shell/ui/main.js';

// As GNOME Shell's own screenshot.js does; a second call changes nothing.
Gio._promisify(Shell.Screenshot.prototype, 'screenshot_window');

const OBJECT_PATH = '/org/gnome/Shell/Extensions/WorkLogScreenshot';
const ERROR_NAME = 'org.gnome.Shell.Extensions.WorkLogScreenshot.Error';
const INTERFACE = `
<node>
    <interface name="org.gnome.Shell.Extensions.WorkLogScreenshot">
        <method name="FocusedWindow">
            <arg type="s" direction="out" name="path" />
        </method>
    </interface>
</node>`;

export default class WorkLogScreenshotExtension {
    enable() {
        this._dbus = Gio.DBusExportedObject.wrapJSObject(INTERFACE, this);
        this._dbus.export(Gio.DBus.session, OBJECT_PATH);
    }

    disable() {
        this._dbus.unexport();
        this._dbus = null;
    }

    // Writes a PNG of the focused window, with its title bar, into your runtime folder (only you can read it, and
    // it is in memory), and answers with its path. The caller deletes it.
    async FocusedWindowAsync(_parameters, invocation) {
        if (Main.sessionMode.isLocked) {
            invocation.return_dbus_error(ERROR_NAME, 'The screen is locked');
            return;
        }
        if (global.display.get_focus_window() === null) {
            invocation.return_dbus_error(ERROR_NAME, 'No window has the focus');
            return;
        }

        const path = GLib.build_filenamev([GLib.get_user_runtime_dir(), `work-log-screenshot-${GLib.uuid_string_random()}.png`]);
        const file = Gio.File.new_for_path(path);
        try {
            const stream = file.create(Gio.FileCreateFlags.PRIVATE, null);
            try {
                // With the frame (its title bar shows which window it was), without the mouse pointer.
                await new Shell.Screenshot().screenshot_window(true, false, stream);
            } finally {
                stream.close(null);
            }
            invocation.return_value(new GLib.Variant('(s)', [path]));
        } catch (error) {
            try {
                file.delete(null);
            } catch {
                // It was never written.
            }
            invocation.return_dbus_error(ERROR_NAME, String(error.message ?? error));
        }
    }
}
