<?php
/**
 * Plugin Name: AP Site Ownership & Recovery Kit
 * Description: Lightweight site ownership snapshot and recovery-ready report for WordPress admins.
 * Version: 0.1.0
 * Author: AP Systems Lab
 * License: GPLv2 or later
 * Text Domain: ap-recovery-kit
 * Requires at least: 6.0
 * Tested up to: 6.9
 */

if (!defined('ABSPATH')) {
    exit;
}

class AP_Recovery_Kit {
    const VERSION    = '0.1.0';
    const OPTION_KEY = 'ap_recovery_kit_settings';
    const CRON_HOOK  = 'ap_recovery_kit_weekly_email';

    private static $instance = null;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_init', [$this, 'register_settings']);

        add_action('admin_post_ap_recovery_kit_download_report', [$this, 'handle_download_report']);
        add_action(self::CRON_HOOK, [$this, 'send_weekly_snapshot']);

        register_activation_hook(__FILE__, [__CLASS__, 'on_activate']);
        register_deactivation_hook(__FILE__, [__CLASS__, 'on_deactivate']);
    }

    public static function on_activate() {
        $settings = get_option(self::OPTION_KEY, []);
        $enabled  = !empty($settings['weekly_email_enabled']);

        if ($enabled && !wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'weekly', self::CRON_HOOK);
        }
    }

    public static function on_deactivate() {
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        if ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
        }
    }

    public function add_menu() {
        add_management_page(
            'AP Recovery Kit',
            'AP Recovery Kit',
            'manage_options',
            'ap-recovery-kit',
            [$this, 'render_page']
        );
    }

    public function register_settings() {
        register_setting('ap_recovery_kit_group', self::OPTION_KEY, [
            'type'              => 'array',
            'sanitize_callback' => [$this, 'sanitize_settings'],
            'default'           => [],
        ]);

        add_settings_section(
            'ap_recovery_kit_section',
            'Settings',
            '__return_false',
            'ap_recovery_kit_page'
        );

        add_settings_field(
            'weekly_email_enabled',
            'Weekly email snapshot',
            [$this, 'field_weekly_email'],
            'ap_recovery_kit_page',
            'ap_recovery_kit_section'
        );
    }

    public function sanitize_settings($input) {
        $out = [];
        $out['weekly_email_enabled'] = !empty($input['weekly_email_enabled']) ? 1 : 0;

        // Reschedule cron based on new setting.
        $timestamp = wp_next_scheduled(self::CRON_HOOK);

        if ($out['weekly_email_enabled']) {
            if (!$timestamp) {
                wp_schedule_event(time() + HOUR_IN_SECONDS, 'weekly', self::CRON_HOOK);
            }
        } else {
            if ($timestamp) {
                wp_unschedule_event($timestamp, self::CRON_HOOK);
            }
        }

        return $out;
    }

    public function field_weekly_email() {
        $settings = $this->get_settings();
        $checked  = !empty($settings['weekly_email_enabled']) ? 'checked' : '';

        echo '<label>';
        echo '<input type="checkbox" name="' . esc_attr(self::OPTION_KEY) . '[weekly_email_enabled]" value="1" ' . $checked . ' />';
        echo ' Send a weekly ownership snapshot to the site admin email.';
        echo '</label>';
        echo '<p class="description">This email includes basic site details, active theme/plugins summary, and admin users list.</p>';
    }

    private function get_settings() {
        $defaults = [
            'weekly_email_enabled' => 0,
        ];
        $saved = get_option(self::OPTION_KEY, []);
        if (!is_array($saved)) {
            $saved = [];
        }
        return wp_parse_args($saved, $defaults);
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            return;
        }

        $data = $this->collect_site_data();

        echo '<div class="wrap">';
        echo '<h1>AP Site Ownership & Recovery Kit</h1>';
        echo '<p>Generate a simple ownership report and keep a recovery-ready snapshot of your site.</p>';

        echo '<hr />';

        echo '<h2>Current Snapshot</h2>';
        echo '<table class="widefat striped" style="max-width:900px;">';
        echo '<tbody>';

        $this->row('Site Name', $data['site_name']);
        $this->row('Site URL', $data['site_url']);
        $this->row('WordPress Version', $data['wp_version']);
        $this->row('PHP Version', $data['php_version']);
        $this->row('Active Theme', $data['theme_name'] . ' (' . $data['theme_slug'] . ')');
        $this->row('Active Plugins', (string) $data['active_plugins_count']);

        echo '</tbody></table>';

        echo '<h3 style="margin-top:18px;">Admin Users</h3>';
        $this->render_admin_table_admin($data['admins']);

        echo '<hr />';

        echo '<h2>Download Ownership Report</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ap_recovery_kit_download_report" />';
        wp_nonce_field('ap_recovery_kit_download_report');
        submit_button('Download Report (HTML)', 'primary');
        echo '</form>';

        echo '<hr />';

        echo '<h2>Settings</h2>';
        echo '<form method="post" action="options.php">';
        settings_fields('ap_recovery_kit_group');
        do_settings_sections('ap_recovery_kit_page');
        submit_button('Save Settings');
        echo '</form>';

        echo '<p style="color:#666;max-width:900px;margin-top:18px;">';
        echo 'Note: This plugin provides documentation and prevention support for site ownership. ';
        echo 'It does not access or restore WordPress.com account billing or identity records.';
        echo '</p>';

        echo '</div>';
    }

    private function row($label, $value) {
        echo '<tr>';
        echo '<th style="width:220px;">' . esc_html($label) . '</th>';
        echo '<td>' . esc_html($value) . '</td>';
        echo '</tr>';
    }

    /**
     * Consistent admin users table for wp-admin page.
     */
    private function render_admin_table_admin($admins) {
        if (empty($admins) || !is_array($admins)) {
            echo '<p>No admin users found.</p>';
            return;
        }

        echo '<table class="widefat striped" style="max-width:900px;">';
        echo '<thead><tr><th>Username</th><th>Email</th><th>Roles</th></tr></thead><tbody>';

        foreach ($admins as $a) {
            $login = isset($a['user_login']) ? $a['user_login'] : '';
            $email = isset($a['user_email']) ? $a['user_email'] : '';
            $roles = (isset($a['roles']) && is_array($a['roles'])) ? $a['roles'] : [];

            echo '<tr>';
            echo '<td>' . esc_html($login) . '</td>';
            echo '<td>' . esc_html($email) . '</td>';
            echo '<td>' . esc_html(implode(', ', $roles)) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table>';
    }

    private function collect_site_data() {
        $theme          = wp_get_theme();
        $active_plugins = (array) get_option('active_plugins', []);

        // Use full WP_User objects so roles are reliable.
        $admin_users = get_users([
            'role__in' => ['administrator'],
            'fields'   => 'all',
        ]);

        $admin_rows = [];

        if (!empty($admin_users)) {
            foreach ($admin_users as $u) {
                if (!($u instanceof WP_User)) {
                    $u = get_userdata(isset($u->ID) ? $u->ID : 0);
                }

                if (!$u) {
                    continue;
                }

                $admin_rows[] = [
                    'user_login' => $u->user_login ?? '',
                    'user_email' => $u->user_email ?? '',
                    'roles'      => (is_array($u->roles) ? $u->roles : []),
                ];
            }
        }

        return [
            'site_name'            => get_bloginfo('name'),
            'site_url'             => home_url(),
            'wp_version'           => get_bloginfo('version'),
            'php_version'          => PHP_VERSION,
            'theme_name'           => $theme->get('Name'),
            'theme_slug'           => $theme->get_stylesheet(),
            'active_plugins_count' => count($active_plugins),
            'active_plugins'       => $active_plugins,
            'admins'               => $admin_rows,
        ];
    }

    public function handle_download_report() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('ap_recovery_kit_download_report');

        $data    = $this->collect_site_data();
        $plugins = [];

        if (!empty($data['active_plugins']) && is_array($data['active_plugins'])) {
            foreach ($data['active_plugins'] as $p) {
                $plugins[] = $p;
            }
        }

        $date     = gmdate('Y-m-d H:i:s') . ' UTC';
        $filename = 'ap-site-ownership-report-' . gmdate('Y-m-d') . '.html';

        header('Content-Type: text/html; charset=utf-8');
        header('Content-Disposition: attachment; filename=' . $filename);

        echo '<!doctype html><html><head><meta charset="utf-8"><title>AP Site Ownership Report</title>';
        echo '<style>body{font-family:system-ui,Arial,sans-serif;padding:24px;line-height:1.4}';
        echo 'h1{margin:0 0 8px} table{border-collapse:collapse;width:100%;max-width:900px}';
        echo 'th,td{border:1px solid #ddd;padding:8px;text-align:left}';
        echo 'th{background:#f6f6f6;width:220px} code{background:#f6f6f6;padding:2px 4px}</style>';
        echo '</head><body>';

        echo '<h1>AP Site Ownership & Recovery Report</h1>';
        echo '<p>Generated: ' . esc_html($date) . '</p>';

        echo '<h2>Site Details</h2>';
        echo '<table><tbody>';
        echo '<tr><th>Site Name</th><td>' . esc_html($data['site_name']) . '</td></tr>';
        echo '<tr><th>Site URL</th><td>' . esc_html($data['site_url']) . '</td></tr>';
        echo '<tr><th>WordPress Version</th><td>' . esc_html($data['wp_version']) . '</td></tr>';
        echo '<tr><th>PHP Version</th><td>' . esc_html($data['php_version']) . '</td></tr>';
        echo '<tr><th>Active Theme</th><td>' . esc_html($data['theme_name']) . ' (' . esc_html($data['theme_slug']) . ')</td></tr>';
        echo '<tr><th>Active Plugins Count</th><td>' . esc_html((string) $data['active_plugins_count']) . '</td></tr>';
        echo '</tbody></table>';

        echo '<h2 style="margin-top:22px;">Admin Users</h2>';
        if (!empty($data['admins']) && is_array($data['admins'])) {
            echo '<table><thead><tr><th>Username</th><th>Email</th><th>Roles</th></tr></thead><tbody>';
            foreach ($data['admins'] as $a) {
                $login = isset($a['user_login']) ? $a['user_login'] : '';
                $email = isset($a['user_email']) ? $a['user_email'] : '';
                $roles = (isset($a['roles']) && is_array($a['roles'])) ? $a['roles'] : [];

                echo '<tr>';
                echo '<td>' . esc_html($login) . '</td>';
                echo '<td>' . esc_html($email) . '</td>';
                echo '<td>' . esc_html(implode(', ', $roles)) . '</td>';
                echo '</tr>';
            }
            echo '</tbody></table>';
        } else {
            echo '<p>No admin users found.</p>';
        }

        echo '<h2 style="margin-top:22px;">Active Plugins (technical list)</h2>';
        if (!empty($plugins)) {
            echo '<ul>';
            foreach ($plugins as $p) {
                echo '<li><code>' . esc_html($p) . '</code></li>';
            }
            echo '</ul>';
        } else {
            echo '<p>No active plugins detected.</p>';
        }

        echo '<p style="margin-top:28px;color:#555;">';
        echo 'This report is for site ownership documentation and recovery preparedness. ';
        echo 'It does not access or restore WordPress.com account billing or identity records.';
        echo '</p>';

        echo '</body></html>';
        exit;
    }

    public function send_weekly_snapshot() {
        $settings = $this->get_settings();
        if (empty($settings['weekly_email_enabled'])) {
            return;
        }

        $data = $this->collect_site_data();

        $to = get_option('admin_email');
        if (!$to) {
            return;
        }

        $subject = 'AP Recovery Kit — Weekly Site Snapshot';

        $lines   = [];
        $lines[] = 'Site Name: ' . $data['site_name'];
        $lines[] = 'Site URL: ' . $data['site_url'];
        $lines[] = 'WordPress: ' . $data['wp_version'];
        $lines[] = 'PHP: ' . $data['php_version'];
        $lines[] = 'Theme: ' . $data['theme_name'] . ' (' . $data['theme_slug'] . ')';
        $lines[] = 'Active Plugins: ' . $data['active_plugins_count'];
        $lines[] = '';
        $lines[] = 'Admin Users:';

        if (!empty($data['admins']) && is_array($data['admins'])) {
            foreach ($data['admins'] as $a) {
                $login = isset($a['user_login']) ? $a['user_login'] : '';
                $email = isset($a['user_email']) ? $a['user_email'] : '';
                $roles = (isset($a['roles']) && is_array($a['roles'])) ? $a['roles'] : [];

                $lines[] = '- ' . $login . ' <' . $email . '> (' . implode(', ', $roles) . ')';
            }
        } else {
            $lines[] = '- None found';
        }

        $message = implode("\n", $lines);

        wp_mail($to, $subject, $message);
    }
}

// Ensure weekly schedule exists in WordPress.
add_filter('cron_schedules', function($schedules) {
    if (!isset($schedules['weekly'])) {
        $schedules['weekly'] = [
            'interval' => 7 * DAY_IN_SECONDS,
            'display'  => __('Once Weekly'),
        ];
    }
    return $schedules;
});

AP_Recovery_Kit::instance();
