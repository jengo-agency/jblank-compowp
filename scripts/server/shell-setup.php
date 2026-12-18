#!/usr/bin/env php
<?php
/**
 * WordPress Composer Setup Script v2.0
 *
 * PHASED SETUP: Phase 1 (Composer + Subdirectory) → Phase 2 (WP-Config) → Phase 3 (Verify) → Phase 4 (Server)
 *
 * Usage: php shell-setup.php [--check|--fix]
 * Quick Start (run this command):
 * curl -s https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/scripts/server/shell-setup.php | php -- --check
 */

const SCRIPT_VERSION = '2.0.0';
const REQUIRED_PHP_VERSION = '8.2';
const MIN_COMPOSER_VERSION = '2.8';

const JENGO_ORG = 'jengo-agency';
const PARENT_THEME = 'jblank';
const KINSTA_MU_PLUGIN = 'wp-content/mu-plugins/kinsta-mu-plugins.php';
const OBJECT_CACHE_DROPIN = 'wp-content/object-cache.php';

const REQUIRED_PHP_EXTENSIONS = ['mysqli', 'curl', 'json', 'mbstring', 'zip'];

/**
 * Check if all required PHP extensions are available
 */
function check_php_extensions(): bool {
    $missing_extensions = [];

    foreach (REQUIRED_PHP_EXTENSIONS as $extension) {
        if (!extension_loaded($extension)) {
            $missing_extensions[] = $extension;
        }
    }

    if (empty($missing_extensions)) {
        output_success("All required PHP extensions are available");
        return true;
    }

    foreach ($missing_extensions as $extension) {
        output_error("Missing required PHP extension: $extension");
    }

    output_error("Please install the missing extensions:");
    output_error("  - Ubuntu/Debian: apt-get install php-{extension} (e.g., php-mysqli, php-curl)");
    output_error("  - CentOS/RHEL: yum install php-{extension} (or dnf for newer versions)");
    output_error("  - macOS: brew install php@{required_version} (or use pecl install {extension})");
    output_error("  - Or add to your php.ini: extension={extension}.so");
    return false;
}

/**
 * Check if Composer is available and meets minimum version
 */
function check_composer_version(): bool {
    if (!command_exists('composer')) {
        output_error("Composer not found in system PATH");
        output_error("Please install Composer:");
        output_error("  - curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer");
        output_error("  - Or follow instructions at: https://getcomposer.org/download/");
        return false;
    }

    // Get composer version
    $command = 'composer --version 2>&1';
    $output = [];
    $return_code = 0;
    exec($command, $output, $return_code);

    if ($return_code !== 0) {
        output_error("Failed to get Composer version");
        return false;
    }

    $version_output = trim(implode(' ', $output));

    // Extract version number
    if (preg_match('/Version (\d+\.\d+\.\d+)/i', $version_output, $matches)) {
        $version = $matches[1];

        if (version_compare($version, MIN_COMPOSER_VERSION, '>=')) {
            output_success("Composer $version is available (minimum required: " . MIN_COMPOSER_VERSION . ")");
            return true;
        } else {
            output_error("Composer version $version is too old");
            output_error("Please upgrade Composer to version " . MIN_COMPOSER_VERSION . " or later");
            output_error("Upgrade command: composer self-update");
            return false;
        }
    }

    output_error("Could not parse Composer version from output: $version_output");
    return false;
}

const WP_DIR_PERMISSIONS = 0755;
const WP_FILE_PERMISSIONS = 0644;

const WP_FILES_TO_CLEAN = [
    'wp-admin', 'wp-includes', 'wp-activate.php', 'wp-blog-header.php',
    'wp-comments-post.php', 'wp-config-sample.php', 'wp-cron.php',
    'wp-links-opml.php', 'wp-load.php', 'wp-login.php', 'wp-mail.php',
    'wp-settings.php', 'wp-signup.php', 'wp-trackback.php', 'xmlrpc.php',
    'license.txt', 'readme.html', '.htaccess'
];

// Color output functions for better UX
function output_success($message) {
    echo "\033[32m✓ $message\033[0m\n";
}

function output_error($message) {
    echo "\033[31m✗ $message\033[0m\n";
}

function output_warning($message) {
    echo "\033[33m⚠ $message\033[0m\n";
}

function output_info($message) {
    echo "\033[34mℹ $message\033[0m\n";
}

// Check PHP version
if (version_compare(PHP_VERSION, REQUIRED_PHP_VERSION, '<')) {
    output_error("PHP " . REQUIRED_PHP_VERSION . " or higher is required. Current version: " . PHP_VERSION);
    exit(1);
}

// Enforce CLI mode
if (php_sapi_name() !== 'cli') {
    output_error("This script must be run from the command line.");
    exit(1);
}

// Enforce exec availability
if (!function_exists('exec') || !function_exists('shell_exec')) {
    output_error("The 'exec' and 'shell_exec' functions are required but not available.");
    exit(1);
}

// Run pre-flight checks (before downloading samples)
if (!check_php_extensions()) {
    exit(1);
}
if (!check_composer_version()) {
    exit(1);
}

// Download required sample files from the same repo
download_sample_files();

output_info("WordPress Composer Setup Tool v" . SCRIPT_VERSION);
output_info("Working directory: " . getcwd());

// Parse command line arguments
$args = $argv;
array_shift($args); // remove script name

if (empty($args)) {
    echo "\n";
    output_info("WordPress Composer Setup Tool v" . SCRIPT_VERSION);
    echo "\n";
    echo "  Usage:   php shell-setup.php [--check|--fix] [--website=<url>]\n";
    echo "\n";
    echo "  --check          Read-only audit: reports what is wrong without changing anything\n";
    echo "  --fix            Applies all fixes: composer install, wp-config, theme activation\n";
    echo "  --website=<url>  Website URL, for --fix in automation (non-interactive). Without\n";
    echo "                   it, --fix requires an interactive terminal so it can prompt you.\n";
    echo "\n";
    echo "  Quick start, interactive (recommended — run directly on the server):\n";
    echo "    curl -o shell-setup.php https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/scripts/server/shell-setup.php\n";
    echo "    php shell-setup.php --check\n";
    echo "    php shell-setup.php --fix\n";
    echo "\n";
    echo "  Automation / CI (non-interactive, requires --website):\n";
    echo "    curl -s https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/scripts/server/shell-setup.php | php -- --fix --website=https://example.com\n";
    echo "\n";
    exit(0);
}

$mode = 'check';
$website_arg = null;
foreach ($args as $arg) {
    if ($arg === '--fix') {
        $mode = 'fix';
    } elseif ($arg === '--check') {
        $mode = 'check';
    } elseif (str_starts_with($arg, '--website=')) {
        $website_arg = substr($arg, strlen('--website='));
    } else {
        output_error("Unknown argument: $arg");
        output_info("Usage: php shell-setup.php [--check|--fix] [--website=<url>]");
        exit(1);
    }
}

output_info("Running in " . strtoupper($mode) . " mode");

// --fix with no TTY and no --website would silently apply guessed defaults
// (mywebsite, example.com, ...) which is never what you actually want.
if ($mode === 'fix' && $website_arg === null && !is_interactive()) {
    output_error("Refusing to run --fix non-interactively without --website=<url>.");
    output_error("Without a terminal to prompt you and without --website, --fix would silently");
    output_error("apply guessed defaults (mywebsite, example.com, ...) instead of your real setup.");
    echo "\n";
    output_info("To fix this, either:");
    output_info("  1. Run interactively (recommended) — download the script, then run it locally so it can prompt you:");
    output_info("       curl -o shell-setup.php https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/scripts/server/shell-setup.php");
    output_info("       php shell-setup.php --fix");
    output_info("  2. Or run non-interactively for automation, by specifying the website explicitly:");
    output_info("       curl -s https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/scripts/server/shell-setup.php | php -- --fix --website=https://example.com");
    exit(1);
}

// PHASED EXECUTION FLOW

// PHASE 1: WordPress subdirectory + Composer setup
output_info("🚀 PHASE 1: Composer + WordPress subdirectory setup");
$user_input_phase1 = [];
if ($mode === 'fix') {
    $user_input_phase1 = get_phase1_user_input();
}
$phase1_result = run_phase_1($user_input_phase1);

if (!$phase1_result['success']) {
    output_error("Phase 1 failed. Cannot proceed.");
    exit(1);
}
$user_input_phase1 = array_merge($user_input_phase1, $phase1_result['composer_data']);

output_success("✅ Phase 1 completed successfully!");

// PHASE 2: wp-config analysis and fixes
output_info("🔧 PHASE 2: wp-config analysis and configuration");
$user_input_phase2 = [];
if ($mode === 'fix') {
    $user_input_phase2 = get_phase2_user_input();
}
$phase2_success = run_phase_2($user_input_phase1, $user_input_phase2);

if (!$phase2_success) {
    output_error("Phase 2 failed.");
    exit(1);
}
output_success("✅ Phase 2 completed successfully!");


// PHASE 3: Installation Verification
output_info("🔍 PHASE 3: Verifying WordPress Installation");
$phase3_success = run_phase_3($mode, $user_input_phase1);

if($phase3_success) {
    output_success("✅ Phase 3 completed successfully!");
} else {
    output_error("Phase 3 verification failed.");
    exit(1);
}

// PHASE 4: Server Environment Setup
output_info("🖥️  PHASE 4: Server Environment Setup");
$phase4_success = run_log_purge_setup($mode);

if ($phase4_success) {
    output_success("✅ Phase 4 completed successfully!");
} else {
    output_warning("Phase 4 completed with warnings.");
}

output_success("🎉 WordPress setup completed successfully!");

if ($mode === 'fix') {
    output_info("Next step: run 'composer setup' to configure git identity and SSH access for the theme repo.");
}

/**
 * Download and execute a remote shell script safely
 */
function execute_remote_shell(string $script_url, string $mode, string $script_name = 'script'): bool {
    output_info("Setting up $script_name...");
    
    if ($mode === 'check') {
        output_info("$script_name would be downloaded and executed in fix mode.");
        return true;
    }

    $result = fetch_url($script_url, true);
    if ($result === null || $result['http_code'] !== '200') {
        output_error("Failed to download $script_name from $script_url");
        return false;
    }

    $tmp_file = sys_get_temp_dir() . '/' . $script_name . '_' . uniqid() . '.sh';
    if (file_put_contents($tmp_file, $result['body']) === false) {
        output_error("Failed to write temporary script for $script_name.");
        return false;
    }
    chmod($tmp_file, 0755);

    output_info("Executing $script_name...");
    $output = shell_exec($tmp_file . ' 2>&1');
    unlink($tmp_file);

    if ($output === null) {
        output_error("Failed to execute $script_name.");
        return false;
    }

    output_info("$script_name output:\n" . trim((string)$output));
    output_success("$script_name executed.");
    return true;
}

/**
 * Run log purge setup script
 */
function run_log_purge_setup(string $mode): bool {
    $url = 'https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/scripts/server/install-log-purge.sh';
    return execute_remote_shell($url, $mode, 'log-purge');
}

/**
 * PHASE 1: WordPress subdirectory + Composer setup
 */
function run_phase_1(array $user_input): array {
    global $mode;

    // Composer setup pipeline
    $composer_data = check_composer_json($mode);
    $composer_data = check_wp_dependency($composer_data, $mode);
    $composer_data = check_pricore($composer_data, $mode);
    $composer_data = check_repository($composer_data, $user_input, $mode);

    if ($mode === 'fix') {
        $composer_data = normalize_composer_json_object_fields($composer_data);
        file_put_contents('composer.json', json_encode($composer_data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        output_success("composer.json updated successfully.");
    }

    // Run composer install (only in fix mode)
    if ($mode === 'fix') {
        if (!run_composer_install()) {
            return ['success' => false, 'composer_data' => []];
        }
        // After composer install, we can clean up themes
        fix_themes_plugins();
    } elseif (!is_dir('wp') || !file_exists('wp/wp-settings.php')) {
        output_error("WordPress not found in 'wp' directory. Please run in --fix mode to set up.");
        return ['success' => false, 'composer_data' => []]; // WordPress not installed
    }

    // 5. Clean root files (only in fix mode)
    $files_result = check_wp_files_clean($mode);
    $files_ok = $files_result['status'];

    if (!$files_ok && $mode === 'check') {
        output_error($files_result['message']);
    }

    // 6. Check index.php
    $index_ok = check_index_php($mode);

    // 7. Verify WordPress structure
    $success = $files_ok && $index_ok && is_dir('wp') && file_exists('wp/wp-settings.php');
    
    return ['success' => $success, 'composer_data' => $composer_data];
}

/**
 * PHASE 3: Installation verification
 */
function run_phase_3($mode, $composer_data): bool {

    // 1. Cleanup Kinsta MU plugin, will crash otherwise
    if (!cleanup_mu_plugins($mode)) {
        return false;
    }

    // 1.5. Cleanup stray object-cache.php drop-in, will crash otherwise
    if (!cleanup_object_cache_dropin($mode)) {
        return false;
    }

    // 2. Load wp-config.php to make DB constants available
    if (file_exists('wp-config.php')) {
        // Use a function to include the file to scope it
        include_wp_config();
    } else {
        output_error("Cannot run DB check because wp-config.php is missing.");
        return false;
    }

    // 3. Test DB connection
    $db_check = check_database_connection();
    if (!$db_check['status']) {
        output_error("Database connection check failed. " . $db_check['message']);
        return false; // Blocking error
    }
    output_success("Database connection successful.");

    // 2.5. Check database URL consistency with wp-config.php
    if (!check_db_url_consistency($mode)) {
        if ($mode === 'check') {
            output_error("Database URL consistency check failed.");
            return false;
        }
        // In fix mode, the function already made the necessary changes
        output_success("Database URL consistency check completed.");
    } else {
        output_success("Database URL consistency check passed.");
    }

    // 4. Setup logging directory
    if (!setup_logging_directory($mode)) {
        return false;
    }

    // Check file permissions (WordPress standard)
    if (!check_file_permissions($mode)) {
        return false;
    }

    // Check environment settings (informational)
    check_environment_settings();

    // 5. Bootstrap WordPress to check environment and themes
    if (!file_exists('wp/wp-load.php')) {
        output_error("wp/wp-load.php not found. Cannot bootstrap WordPress.");
        return false;
    }
    // Plugins like Polylang call pll_get_requested_url() during init which
    // requires these $_SERVER keys. Stub them when running in CLI.
    $_SERVER['HTTP_HOST']   ??= 'localhost';
    $_SERVER['REQUEST_URI'] ??= '/';
    require_once 'wp/wp-load.php';
    output_success("WordPress environment bootstrapped successfully.");

    // 6. Validate themes
    if (!validate_themes($composer_data)) {
        return false;
    }

    // 7. Final check: Verify WP_HOME URL accessibility and security
    if (!check_wp_home_accessibility()) {
        output_error("WP_HOME URL accessibility check failed.");
        return false;
    }

    return true;
}


/**
 * Includes the wp-config.php file in a sandboxed function.
 */
function include_wp_config() {
    require_once 'wp-config.php';
}

/**
 * Cleanup Kinsta specific must-use plugins.
 */
function cleanup_mu_plugins($mode): bool {
    $kinsta_mu_plugin = 'wp-content/mu-plugins/kinsta-mu-plugins.php';
    if (file_exists($kinsta_mu_plugin)) {
        output_warning("Found Kinsta MU plugin at: $kinsta_mu_plugin");
        if ($mode === 'fix') {
            if (unlink($kinsta_mu_plugin)) {
                output_success("Removed Kinsta MU plugin.");
            } else {
                output_error("Failed to remove Kinsta MU plugin.");
                return false;
            }
        }
    } else {
        output_info("Kinsta MU plugin not found (which is good).");
    }
    return true;
}

/**
 * Cleanup a stray wp-content/object-cache.php drop-in.
 *
 * This project does not use an external object cache. A leftover drop-in
 * (often injected by the host, e.g. Kinsta's Redis integration) will fatal
 * WordPress if it tries to connect to a memcache/redis backend that isn't
 * configured here.
 */
function cleanup_object_cache_dropin($mode): bool {
    if (file_exists(OBJECT_CACHE_DROPIN)) {
        output_warning("Found object-cache.php drop-in at: " . OBJECT_CACHE_DROPIN);
        if ($mode === 'fix') {
            if (unlink(OBJECT_CACHE_DROPIN)) {
                output_success("Removed object-cache.php drop-in.");
            } else {
                output_error("Failed to remove object-cache.php drop-in.");
                return false;
            }
        }
    } else {
        output_info("object-cache.php drop-in not found (which is good).");
    }
    return true;
}

/**
 * Setup logging directory and file.
 */
function setup_logging_directory($mode): bool {
    // Get home directory in a cross-platform way
    $home_dir = getenv('HOME');
    if (!$home_dir) {
        // Fallback for non-unix systems
        $home_dir = getenv('HOMEDRIVE') . getenv('HOMEPATH');
    }

    if (!$home_dir) {
        output_error("Could not determine home directory.");
        return false;
    }

    $web_dir = $home_dir . '/web';
    $log_file = $web_dir . '/jlogger.log';

    if (!is_dir($web_dir)) {
        output_warning("Logging directory not found: $web_dir");
        if ($mode === 'fix') {
            if (mkdir($web_dir, 0755, true)) {
                output_success("Created logging directory.");
            } else {
                output_error("Failed to create logging directory.");
                return false;
            }
        }
    }

    if (!file_exists($log_file)) {
        output_warning("Log file not found: $log_file");
        if ($mode === 'fix') {
            if (touch($log_file)) {
                output_success("Created log file.");
            } else {
                output_error("Failed to create log file.");
                return false;
            }
        }
    } else {
         output_success("Log file already exists.");
    }

    return true;
}

/**
 * Reads vendor/composer/installed.json and returns the raw package
 * records (keyed by package name), as resolved by Composer. This is the
 * authoritative source for what actually got installed and where: a
 * package's require-key text is not reliable, since a package can be
 * renamed and kept resolvable via a `replace` entry (e.g. the require key
 * "jengo-agency/ocim-2024" can be satisfied by a package whose own name
 * is "jengo-agency/ocim-v3"), and its install folder can be overridden
 * via `extra.installer-name` independently of its package name.
 */
function get_composer_installed_packages(): array {
    static $pkgs = null;
    if ($pkgs !== null) return $pkgs;

    $pkgs = [];
    $file = 'vendor/composer/installed.json';
    if (!file_exists($file)) return $pkgs;

    $data = json_decode(file_get_contents($file), true);
    $packages = $data['packages'] ?? (is_array($data) ? $data : []);
    foreach ($packages as $pkg) {
        if (!isset($pkg['name'])) continue;
        $pkgs[$pkg['name']] = $pkg;
    }
    return $pkgs;
}

/**
 * Validates the installed and active themes.
 */
function validate_themes(array $composer_data): bool {
    global $mode; // Add this to access the mode
    $jengo_themes = [];
    $installed_packages = get_composer_installed_packages();
    $file = 'vendor/composer/installed.json';

    // Derive jengo-agency theme slugs from what Composer actually
    // installed (by package type), not from composer.json's require
    // keys, since those can point at a renamed/replaced package name.
    foreach ($installed_packages as $name => $pkg) {
        if (!str_starts_with((string)$name, 'jengo-agency/')) continue;
        if (($pkg['type'] ?? '') !== 'wordpress-theme') continue;
        if (!isset($pkg['install-path'])) continue;
        $resolved = realpath(dirname($file) . '/' . $pkg['install-path']);
        if ($resolved !== false) {
            $jengo_themes[] = basename($resolved);
        }
    }

    // Fallback: if installed.json isn't available, fall back to
    // guessing from composer.json's require keys directly.
    if (empty($jengo_themes) && isset($composer_data['require'])) {
        foreach ($composer_data['require'] as $pkg => $version) {
            if (str_starts_with((string)$pkg, 'jengo-agency/')) {
                $parts = explode('/', (string)$pkg);
                $jengo_themes[] = end($parts);
            }
        }
    }

    if (empty($jengo_themes)) {
        output_error("Could not find any themes from 'jengo-agency' in composer.json.");
        return false;
    }

    // Clear theme cache and fetch once
    wp_clean_themes_cache();
    $all_themes = wp_get_themes();
    $expected_theme_repo = '';

    // If there is more than one jengo theme, we need to find the child theme
    if(count($jengo_themes) > 1) {
        foreach ($jengo_themes as $theme_slug) {
            $theme = $all_themes[$theme_slug] ?? null;
            if ($theme && $theme->parent()) {
                // Check if the parent is also a jengo theme
                $parent_slug = $theme->parent()->get_stylesheet();
                if (in_array($parent_slug, $jengo_themes)) {
                    $expected_theme_repo = $theme_slug; // This is the child theme
                    break;
                }
            }
        }
    } else {
        $expected_theme_repo = $jengo_themes[0];
    }

    if (empty($expected_theme_repo)) {
        // Fallback to the first theme if child detection fails
        $expected_theme_repo = $jengo_themes[0];
        output_warning("Could not definitively determine child theme. Falling back to first detected jengo theme: $expected_theme_repo");
    }

    output_info("Expected theme (from Composer's installed packages): $expected_theme_repo");
    $jblank_found = false;
    $project_theme_found = false;

    foreach ($all_themes as $slug => $theme) {
        output_info("Found theme: " . $theme->get('Name') . " (slug: $slug)");
        if ($slug === 'jblank') {
            $jblank_found = true;
        }
        if ($slug === $expected_theme_repo) {
            $project_theme_found = true;
        }
    }

    if (!$jblank_found) output_error("Parent theme 'jblank' is not installed.");
    if (!$project_theme_found) output_error("Project theme '$expected_theme_repo' is not installed.");
    
    if (!$jblank_found || !$project_theme_found) {
        return false; // Stop if themes aren't installed
    }

    $active_theme_slug = wp_get_theme()->get_stylesheet();
    output_info("Active theme is: $active_theme_slug");

    if ($active_theme_slug !== $expected_theme_repo) {
        output_warning("Project theme '$expected_theme_repo' is not the active theme.");
        if ($mode === 'fix') {
            output_info("Activating theme '$expected_theme_repo'...");
            switch_theme($expected_theme_repo);
            // Verify it was switched
            $new_active_theme_slug = wp_get_theme()->get_stylesheet();
            if ($new_active_theme_slug === $expected_theme_repo) {
                output_success("Theme '$expected_theme_repo' activated successfully.");
                $active_theme_slug = $new_active_theme_slug; // Update for final check
            } else {
                output_error("Failed to activate theme '$expected_theme_repo'.");
                return false;
            }
        }
    }

    $validation_passed = $jblank_found && $project_theme_found && ($active_theme_slug === $expected_theme_repo);

    if ($validation_passed) {
        output_success("Theme validation passed.");
        cleanup_default_themes($all_themes, $active_theme_slug);
    } else {
        output_error("Theme validation failed.");
    }

    return $validation_passed;
}

/**
 * Offer to remove bundled WordPress default (twenty*) themes when a custom theme is active.
 */
function cleanup_default_themes(array $all_themes, string $active_theme_slug): void {
    global $website_arg;
    $twenty_themes = [];
    foreach (array_keys($all_themes) as $slug) {
        if (str_starts_with($slug, 'twenty') && $slug !== $active_theme_slug) {
            $twenty_themes[] = $slug;
        }
    }

    if (empty($twenty_themes)) {
        return;
    }

    output_warning("Found default WordPress themes that are not in use: " . implode(', ', $twenty_themes));

    if (!is_interactive() || $website_arg !== null) {
        output_warning("Run interactively with --fix to be prompted for removal.");
        return;
    }

    global $mode;
    if ($mode !== 'fix') {
        return;
    }

    echo "Remove these default themes to keep the installation clean? [y/N]: ";
    $answer = strtolower(trim(fgets(STDIN)));
    if ($answer !== 'y' && $answer !== 'yes') {
        output_info("Skipping default theme removal.");
        return;
    }

    foreach ($twenty_themes as $slug) {
        $theme_dir = get_theme_root() . '/' . $slug;
        if (is_dir($theme_dir)) {
            remove_directory($theme_dir);
            output_success("Removed theme: $slug");
        }
    }
}


/**
 * PHASE 2: wp-config analysis and fixes using robust parsing
 */
function run_phase_2(array $user_input_phase1, array $user_input_phase2): bool {
    global $mode;
    $config_file = 'wp-config.php';
    $sample_config_file = 'wp-config.sample.php';

    if (!file_exists($config_file)) {
        if ($mode === 'fix') {
            if (!file_exists($sample_config_file)) {
                output_error("wp-config.sample.php not found. Cannot create wp-config.php.");
                return false;
            }
            copy($sample_config_file, $config_file);
            output_success("Created wp-config.php from sample.");
        } else {
            output_error("wp-config.php not found. Cannot proceed with Phase 2.");
            return false;
        }
    }

    // Combine user inputs for a complete picture
    $user_input = array_merge($user_input_phase1, $user_input_phase2);

    // Get the ideal state of constants based on user input
    $required_definitions = get_required_wp_config_definitions($user_input);

    update_wp_config_constants($config_file, $required_definitions, $mode);

    // Final validation
    return validate_wp_config_final_parsing($config_file, $required_definitions);
}

/**
 * Parses wp-config.php to extract all defined constants and their values.
 */
function parse_wp_config_constants(string $file_path): array {
    if (!file_exists($file_path)) {
        return [];
    }

    $content = file_get_contents($file_path);
    $constants = [];

    // Robust regex to capture define() statements, ignoring whitespace and comments
    $pattern = '/^\s*define\s*\(\s*[\'"]([A-Z0-9_]+)[\'"]\s*,\s*(.*?)\s*\)\s*;/m';

    if (preg_match_all($pattern, $content, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            // $match[1] is the constant name (e.g., 'WP_HOME')
            // $match[2] is the raw value (e.g., "'https://example.com'")
            $constants[$match[1]] = trim($match[2]);
        }
    }

    return $constants;
}

/**
 * Defines the required constants and their correct values based on user input.
 */
function get_required_wp_config_definitions(array $user_input): array {
    $definitions = [];

    if (!empty($user_input['website_domain'])) {
        $domain = $user_input['website_domain'];
        // Define WP_HOME first, as a simple string
        $definitions['WP_HOME'] = "'$domain'";
        // Define the rest relative to WP_HOME or __DIR__
        $definitions['WP_SITEURL'] = "WP_HOME . '/wp'";
        $definitions['WP_CONTENT_URL'] = "WP_HOME . '/wp-content'";
    }

    $definitions['WP_CONTENT_DIR'] = "__DIR__ . '/wp-content'";

    return $definitions;
}

/**
 * Intelligently updates wp-config.php by adding missing or correcting existing constants.
 */
function update_wp_config_constants(string $config_file, array $required_definitions, string $mode): void {
    $content = file_get_contents($config_file);
    $existing_constants = parse_wp_config_constants($config_file);
    $lines_to_prepend = [];
    $made_changes = false;

    // First, handle corrections for existing, incorrect constants
    foreach ($required_definitions as $name => $value) {
        if (isset($existing_constants[$name]) && $existing_constants[$name] !== $value) {
            $new_definition_line = "define('$name', $value);";
            $pattern = '/^\s*define\s*\(\s*[\'"]' . preg_quote($name, '/') . '[\'"]\s*,\s*.*?\s*\)\s*;/m';
            $content = preg_replace($pattern, $new_definition_line, $content, 1, $count);

            if ($count > 0) {
                output_success("Corrected constant: $name");
                $made_changes = true;
            }
        }
    }

    // Second, build the block of code to prepend if anything is missing.
    // Check for missing constants to add to the top block
    foreach ($required_definitions as $name => $value) {
        if (!isset($existing_constants[$name])) {
            $lines_to_prepend[] = "define('$name', $value);";
        }
    }

    // Check if the autoload script is missing
    if (!str_contains($content, "/vendor/autoload.php")) {
        $lines_to_prepend[] = "\n// Include Composer's autoloader";
        $lines_to_prepend[] = "if (file_exists(__DIR__ . '/vendor/autoload.php')) {";
        $lines_to_prepend[] = "    require_once __DIR__ . '/vendor/autoload.php';";
        $lines_to_prepend[] = "} else {";
        $lines_to_prepend[] = "    error_log('Composer autoloader not found. Please run \"composer install\".');";
        $lines_to_prepend[] = "}";
    }

    // If there's anything to prepend, create the block and add it.
    if (!empty($lines_to_prepend)) {
        $new_block = "<?php\n" . implode("\n", $lines_to_prepend) . "\n?>\n\n";
        $content = $new_block . $content;
        output_info("Prepending new configuration block to the top of wp-config.php.");
        $made_changes = true;
    }

    // Finally, check and fix ABSPATH using the simple and robust parsing method.
    $correct_abspath_value = "__DIR__ . '/wp/'";
    if (!isset($existing_constants['ABSPATH']) || !str_contains((string)$existing_constants['ABSPATH'], '/wp/')) {
        output_warning("ABSPATH is missing or incorrect. " . ($mode=='fix'?"Fixing...":""));
        // This pattern will find the define() line for ABSPATH, regardless of its current value.
        $pattern = '/^\s*define\s*\(\s*[\'"]ABSPATH[\'"]\s*,\s*.*?\s*\)\s*;/m';
        $new_definition_line = "define('ABSPATH', " . $correct_abspath_value . ");";
        
        // Check if the line exists to be replaced.
        if (preg_match($pattern, $content)) {
            $content = preg_replace($pattern, $new_definition_line, $content, 1);
            if($mode=='fix') output_success("Corrected existing ABSPATH definition.");
        } else {
            // If it doesn't exist, inject it before wp-settings.php
            $wp_settings_include = "require_once ABSPATH . 'wp-settings.php';";
            $abspath_block = "/** Absolute path to the WordPress directory. */\n" . $new_definition_line . "\n\n";
            $content = str_replace($wp_settings_include, $abspath_block . $wp_settings_include, $content);
            output_info("Added missing ABSPATH definition.");
        }
        $made_changes = true;
    }


    // Finally, save the file only if changes were made and we are in fix mode.
    if ($made_changes && $mode === 'fix') {
        // Create a backup before writing changes
        $backup_file = $config_file . '.bak';
        if (!file_exists($backup_file)) {
            if (copy($config_file, $backup_file)) {
                output_success("Created backup: $backup_file");
            } else {
                output_warning("Failed to create backup of $config_file");
            }
        }
        file_put_contents($config_file, $content);
        output_success("wp-config.php has been updated.");
    } elseif ($made_changes && $mode === 'check') {
         output_warning("wp-config.php requires changes. Run with --fix to apply them.");
    }
    else {
        output_info("No configuration changes were needed in wp-config.php.");
    }
}


/**
 * Final validation of wp-config.php using parsing.
 */
function validate_wp_config_final_parsing(string $config_file, array $required_definitions): bool {
    $final_constants = parse_wp_config_constants($config_file);
    $errors = [];

    foreach ($required_definitions as $name => $value) {
        if (!isset($final_constants[$name])) {
            $errors[] = "Constant '$name' is missing.";
        } elseif ($final_constants[$name] !== $value) {
            $errors[] = "Constant '$name' is incorrect. Found {$final_constants[$name]}, expected $value.";
        }
    }

    // Add a specific check for ABSPATH
    if (!isset($final_constants['ABSPATH']) || !str_contains((string)$final_constants['ABSPATH'], '/wp/')) {
        $errors[] = "Constant 'ABSPATH' is missing or incorrect. It should point to the '/wp/' directory.";
    }

    if (empty($errors)) {
        output_success("wp-config.php validation passed.");
        return true;
    } else {
        foreach ($errors as $error) {
            output_error($error);
        }
        return false;
    }
}





/**
 * Download sample files from the same GitHub repository
 */
function download_sample_files() {
    $base_url = 'https://raw.githubusercontent.com/jengo-agency/jblank-compowp/main/';

    $files_to_download = [
        'wp-config.sample.php' => $base_url . 'wp-config.sample.php',
        'composer.template.json' => $base_url . 'composer.template.json'
    ];

    foreach ($files_to_download as $local_file => $remote_url) {
        if (!file_exists($local_file)) {
            output_info("Downloading $local_file...");
            $result = fetch_url($remote_url, true);
            if ($result === null || $result['http_code'] !== '200') {
                output_error("Failed to download $local_file from $remote_url");
                exit(1);
            }
            file_put_contents($local_file, $result['body']);
            output_success("Downloaded $local_file");
        }
    }
}

/**
 * Get Phase 1 user input for composer setup (repo name, slug, branch)
 */
function get_phase1_user_input(): array {
    global $website_arg;
    $input = [];

    // --website is an explicit request for non-interactive automation, so it
    // always wins even if a TTY happens to be attached (e.g. CI with a pty).
    $is_interactive = is_interactive() && $website_arg === null;

    // Get defaults from existing composer.json if it exists
    $defaults = get_composer_defaults();

    if ($is_interactive) {
        // Interactive mode - prompt user for input

        // Get theme repo slug
        $theme_repo_default = $defaults['website_repo_slug'] ?: 'mytheme-theme';
        echo "Enter theme repo slug [{$theme_repo_default}]: ";
        $theme_repo_input = trim(fgets(STDIN));
        $input['website_repo_slug'] = sluggify($theme_repo_input ?: $theme_repo_default);


        // Get repo name (website slug)
        $repo_default = $defaults['website_slug'] ?:  $input['website_repo_slug'];
        echo "Enter github (https://github.com/orgs/jengo-agency/repositories) repo name jengo-agency/[{$repo_default}]: ";
        $repo_input = trim(fgets(STDIN));
        $input['website_slug'] = sluggify($repo_input ?: $repo_default);

        // Get Git branch name (script will add "dev-" prefix for Composer)
        $git_branch_default = $defaults['branch_name'] ?: 'main';
        echo "Enter Git branch name (e.g., main, develop) [{$git_branch_default}]: ";
        $git_branch_input = trim(fgets(STDIN));
        $git_branch_name = $git_branch_input ?: $git_branch_default;

        // Store the Git branch name - script will add "dev-" prefix when needed
        $input['branch_name'] = $git_branch_name;



    } else {
        // Non-interactive mode - use --website, environment variables, or defaults
        $website_domain = $website_arg ? normalize_domain($website_arg) : getenv('WP_SETUP_WEBSITE_DOMAIN');
        $slug_from_website = $website_domain ? extract_slug_from_url($website_domain) : null;

        $input['website_slug'] = getenv('WP_SETUP_WEBSITE_SLUG') ?: $slug_from_website ?: $defaults['website_slug'] ?: 'mywebsite';
        $input['website_repo_slug'] = getenv('WP_SETUP_WEBSITE_REPO_SLUG') ?: $defaults['website_repo_slug'] ?: ($input['website_slug'] . '-theme');
        $input['branch_name'] = getenv('WP_SETUP_BRANCH_NAME') ?: $defaults['branch_name'] ?: 'dev-main';

        output_warning("Running in non-interactive mode. Using defaults:");
        output_warning("Website slug: {$input['website_slug']}");
        output_warning("Theme repo slug: {$input['website_repo_slug']}");
        output_warning("Branch name: {$input['branch_name']}");
        output_warning("Set WP_SETUP_WEBSITE_SLUG, WP_SETUP_WEBSITE_REPO_SLUG, and WP_SETUP_BRANCH_NAME environment variables to customize.");
    }

    return $input;
}

/**
 * Get Phase 2 user input for website URL (after wp-config exists)
 */
function get_phase2_user_input(): array {
    global $website_arg;
    $input = [];

    $is_interactive = is_interactive() && $website_arg === null;

    // Get current values from wp-config.php if it exists
    $current_values = get_current_wp_config_values();

    if ($is_interactive) {
        // Interactive mode - prompt user for website URL

        // Get website domain with protocol handling
        $domain_default = $current_values['WP_HOME'] ?: 'https://example.com';
        echo "Enter website URL (e.g., https://example.com) [{$domain_default}]: ";
        $domain_input = trim(fgets(STDIN));
        $input['website_domain'] = normalize_domain($domain_input ?: $domain_default);

    } else {
        // Non-interactive mode - use --website, environment variables, or defaults
        $input['website_domain'] = ($website_arg ? normalize_domain($website_arg) : null)
            ?: getenv('WP_SETUP_WEBSITE_DOMAIN')
            ?: ($current_values['WP_HOME'] ?: 'https://example.com');

        output_warning("Running in non-interactive mode. Using defaults:");
        output_warning("Website domain: {$input['website_domain']}");
        output_warning("Set --website=<url> or the WP_SETUP_WEBSITE_DOMAIN environment variable to customize.");
    }

    return $input;
}

/**
 * Get defaults from existing composer.json
 */
function get_composer_defaults(): array {
    $defaults = [
        'website_slug' => null,
        'website_repo_slug' => null,
        'branch_name' => null
    ];

    if (!file_exists('composer.json')) {
        return $defaults;
    }

    $composer_data = json_decode(file_get_contents('composer.json'), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        return $defaults;
    }

    // Extract website slug from name
    if (isset($composer_data['name'])) {
        $name_parts = explode('/', $composer_data['name']);
        if (count($name_parts) > 0) {
            $defaults['website_slug'] = str_replace('<website-slug>', '', $name_parts[0]);
        }
    }

    // Extract repo slug from repositories or require
    if (isset($composer_data['repositories'])) {
        foreach ($composer_data['repositories'] as $repo) {
            if (isset($repo['url']) && str_contains((string)$repo['url'], 'jengo-agency/')) {
                $url_parts = explode('/', $repo['url']);
                if (count($url_parts) > 1) {
                    $repo_name = end($url_parts);
                    $repo_name = str_replace('.git', '', $repo_name);
                    $repo_name = str_replace('<website-repo-slug>', '', $repo_name);
                    $defaults['website_repo_slug'] = $repo_name;
                    break;
                }
            }
        }
    }

    // Extract branch from require versions
    if (isset($composer_data['require'])) {
        foreach ($composer_data['require'] as $package => $version) {
            if (str_contains((string)$package, 'jengo-agency/') && $version !== '*') {
                // Extract branch name from version constraint like "dev-main"
                if (preg_match('/^dev-([a-zA-Z0-9-]+)$/', $version, $matches)) {
                    $defaults['branch_name'] = $matches[1]; // Extract "main" from "dev-main"
                    break;
                }
            }
        }
    }

    return $defaults;
}

/**
 * Get a database connection for reuse
 */
function get_db_connection(): ?mysqli {
    // Check if database constants are defined
    if (!defined('DB_HOST') || !defined('DB_USER') || !defined('DB_PASSWORD') || !defined('DB_NAME')) {
        return null;
    }

    $db_host = DB_HOST;
    $db_user = DB_USER;
    $db_password = DB_PASSWORD;
    $db_name = DB_NAME;

    // Check if password is placeholder value
    if ($db_password === 'xxx') {
        output_error("DB_PASSWORD is set to placeholder value 'xxx'");
        output_error("Please update your database password in wp-config.php before continuing");
        exit(1); // Halt the script
    }

    // Try to connect to database
    $connection = @mysqli_connect($db_host, $db_user, $db_password, $db_name);

    if (!$connection) {
        $error_message = mysqli_connect_error();
        output_error("Database connection failed: $error_message");
        output_error("Please check your database credentials in wp-config.php");
        return null;
    }

    return $connection;
}

/**
 * Check if we can connect to the database
 */
function is_interactive(): bool {
    return defined('STDIN') && is_resource(STDIN) &&
           function_exists('posix_isatty') && posix_isatty(STDIN);
}

/**
 * Clean constant values by removing surrounding quotes
 */
function clean_constant_value(string $value): string {
    return trim($value, "'\"");
}

/**
 * Check database connection using credentials from wp-config.php
 */
function check_database_connection() {
    $connection = get_db_connection();
    if (!$connection) {
        return [
            'status' => false,
            'critical' => true,
            'message' => 'Database connection failed',
            'fix_function' => null
        ];
    }

    // Connection successful
    mysqli_close($connection);

    return [
        'status' => true,
        'critical' => true,
        'message' => 'Database connection successful',
        'fix_function' => null
    ];
}

/**
 * Check that WP_HOME URL is accessible and meets security requirements
 */
function check_wp_home_accessibility(): bool {
    // Get WP_HOME from wp-config.php
    $config_constants = parse_wp_config_constants('wp-config.php');

    if (!isset($config_constants['WP_HOME'])) {
        output_error("WP_HOME constant not found in wp-config.php");
        output_error("Please ensure WP_HOME is defined in wp-config.php");
        return false;
    }

    $wp_home = trim($config_constants['WP_HOME'], "'\"");
    output_info("Checking accessibility of WP_HOME: $wp_home");

    // 1. Pre-flight check: WP_HOME must start with https://
    if (!preg_match('/^https:\/\//', $wp_home)) {
        output_error("WP_HOME must use HTTPS protocol for security");
        output_error("Current WP_HOME: $wp_home");
        output_error("Please update WP_HOME in wp-config.php to use https://");
        output_error("Example: define('WP_HOME', 'https://yourdomain.com');");
        return false;
    }
    output_success("WP_HOME uses HTTPS protocol");

    // 2. Primary check: WP_HOME must return 200
    $http_code = get_http_status_code($wp_home);
    $waf_blocking_self_requests = false;
    if ($http_code === null) {
        output_error("Cannot check WP_HOME accessibility");
        output_error("This may be due to missing curl, network issues, or DNS problems");
        output_error("Please ensure:");
        output_error("  - curl is installed and available");
        output_error("  - DNS resolves correctly for: $wp_home");
        output_error("  - Site is accessible from this server");
        return false;
    }

    if ($http_code !== '200') {
        // The public request may have been rejected by a CDN/WAF in front
        // of the origin (e.g. Kinsta edge, Cloudflare) rather than by
        // WordPress itself - this commonly happens when the server checks
        // its own public hostname. Corroborate by hitting the local
        // origin directly, bypassing DNS/CDN entirely.
        $local_http_code = get_http_status_code($wp_home, '127.0.0.1');
        if ($local_http_code === '200') {
            $waf_blocking_self_requests = true;
            output_warning("WP_HOME returned HTTP $http_code over the public network, but the local origin responds 200 (OK).");
            output_warning("This looks like a CDN/WAF (e.g. Kinsta edge, Cloudflare) blocking this server's own request to its public hostname, not a WordPress problem.");
            output_success("WP_HOME returns HTTP 200 (OK) from the local origin");
        } else {
            output_error("WP_HOME returned HTTP $http_code instead of 200 (OK)");
            output_error("Site URL: $wp_home");
            output_error("This indicates the WordPress site is not loading properly");
            output_error("Please check:");
            output_error("  - WordPress installation is complete");
            output_error("  - Web server is running and configured correctly");
            output_error("  - No server errors (check web server logs)");
            return false;
        }
    } else {
        output_success("WP_HOME returns HTTP 200 (OK)");
    }

    // The remaining checks (www/HTTPS redirects) only make sense as public
    // requests - they test CDN/edge-level redirect config, which a local
    // origin request bypasses entirely. If the WAF is already known to
    // block this server's own requests to its public hostname, treat
    // failures here as advisory only instead of failing verification.
    $downgrade_to_warning = function (string $message) use ($waf_blocking_self_requests): bool {
        if ($waf_blocking_self_requests) {
            output_warning("$message (skipped: this server's public self-requests are blocked by a CDN/WAF, so this could not be verified)");
            return true;
        }
        output_error($message);
        return false;
    };

    // 3. Check www redirect (if WP_HOME contains www)
    if (str_contains($wp_home, 'www.')) {
        $non_www_url = str_replace('www.', '', $wp_home);
        if (!check_redirect($non_www_url, $wp_home, '301')) {
            if (!$downgrade_to_warning("Missing or incorrect redirect from non-www to www")) {
                output_error("Expected: $non_www_url → 301 (Permanent Redirect) → $wp_home");
                output_error("This affects SEO and user experience");
                output_error("Please configure your web server or CDN to redirect:");
                output_error("  $non_www_url → $wp_home (HTTP 301)");
                return false;
            }
        } else {
            output_success("Non-www to www redirect working correctly (301)");
        }
    }

    // 4. Check HTTP to HTTPS redirect
    $http_url = str_replace('https://', 'http://', $wp_home);
    if (!check_redirect($http_url, $wp_home, '3[0-9][0-9]')) {
        if (!$downgrade_to_warning("Missing or incorrect redirect from HTTP to HTTPS")) {
            output_error("Expected: $http_url → 301/302/307/308 → $wp_home");
            output_error("This is a security requirement - HTTP requests must redirect to HTTPS");
            output_error("Please configure your web server or CDN to redirect:");
            output_error("  $http_url → $wp_home (HTTP 301/302/307/308)");
            return false;
        }
    } else {
        output_success("HTTP to HTTPS redirect working correctly");
    }

    output_success("All URL accessibility checks passed");
    output_info("WP_HOME is properly configured and accessible");
    return true;
}

/**
 * Fetch HTTP URL using native cURL
 */
function fetch_url(string $url, bool $fetch_body = false, ?string $resolve_ip = null): ?array {
    $ch = curl_init($url);
    if ($ch === false) {
        return null;
    }

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => !$fetch_body,
        // Always issue a GET, not HEAD: some WAFs/edge firewalls (Kinsta,
        // Cloudflare, ModSecurity, ...) block HEAD requests or requests
        // with no User-Agent outright, returning a false-positive 403.
        CURLOPT_NOBODY => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; jblank-compowp-setup-check/1.0; +https://github.com/jengo-agency/jblank-compowp)',
        CURLOPT_HTTPHEADER => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ],
    ];

    // Connect straight to the local origin instead of resolving the
    // domain publicly, bypassing any CDN/WAF in front of it (e.g.
    // Cloudflare, Kinsta edge) that may block same-origin/bot-looking
    // requests. TLS SNI/hostname and cert validation still use the real
    // hostname, only the connection target IP changes.
    if ($resolve_ip !== null) {
        $host = parse_url($url, PHP_URL_HOST);
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $port = parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80);
        if ($host !== null) {
            $options[CURLOPT_RESOLVE] = ["$host:$port:$resolve_ip"];
            // The local origin (e.g. behind Kinsta/a CDN) typically serves
            // an internal/self-signed cert, not the public one for $host.
            $options[CURLOPT_SSL_VERIFYPEER] = false;
            $options[CURLOPT_SSL_VERIFYHOST] = false;
        }
    }

    curl_setopt_array($ch, $options);

    $response = curl_exec($ch);
    if ($response === false) {
        curl_close($ch);
        return null;
    }

    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $redirect_url = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
    curl_close($ch);

    return [
        'body' => $fetch_body ? $response : null,
        'http_code' => (string) $http_code,
        'redirect_url' => $redirect_url ? trim($redirect_url) : null
    ];
}

/**
 * Get HTTP status code for a URL using native cURL
 */
function get_http_status_code(string $url, ?string $resolve_ip = null): ?string {
    $meta = fetch_url($url, false, $resolve_ip);
    return $meta ? $meta['http_code'] : null;
}

/**
 * Check if URL redirects to expected target with expected status code using native cURL
 */
function check_redirect(string $from_url, string $expected_target, string $expected_status_pattern): bool {
    output_info("Checking redirect: $from_url");

    $meta = fetch_url($from_url, false);
    if (!$meta) {
        output_error("curl failed for: $from_url");
        return false;
    }

    $actual_status = $meta['http_code'];
    $redirect_url = $meta['redirect_url'];

    output_info("Extracted status code: $actual_status");

    if (!empty($redirect_url)) {
        output_info("Redirect URL: $redirect_url");
    }

    // Check if status code matches expected pattern (301, 302, 307, 308)
    if (!preg_match('/^' . $expected_status_pattern . '$/', $actual_status)) {
        output_error("Status code mismatch - Expected: $expected_status_pattern, Got: $actual_status");
        return false;
    }

    // Check if redirect URL matches expected target
    $redirect_url = trim($redirect_url);
    if (empty($redirect_url)) {
        output_error("No redirect URL provided in response");
        return false; // No redirect URL provided
    }

    // Handle relative redirects by making them absolute
    if (!preg_match('/^https?:\/\//', $redirect_url)) {
        $parsed_url = parse_url($from_url);
        $redirect_url = $parsed_url['scheme'] . '://' . $parsed_url['host'] . $redirect_url;
    }

    // Compare redirect target (normalize both URLs)
    $normalized_expected = normalize_url($expected_target);
    $normalized_actual = normalize_url($redirect_url);

    if ($normalized_actual !== $normalized_expected) {
        output_error("Redirect target mismatch:");
        output_error("  Expected: $normalized_expected");
        output_error("  Actual:   $normalized_actual");
        return false;
    }

    output_info("Redirect validation successful");
    return true;
}

/**
 * Normalize URL for comparison (remove trailing slash, standardize protocol)
 */
function normalize_url(string $url): string {
    $url = rtrim($url, '/');
    $url = preg_replace('/^http:/', 'https:', $url); // Normalize to https
    return $url;
}

/**
 * Check that home and siteurl in database are consistent with wp-config.php constants
 */
function check_db_url_consistency($mode): bool {
    global $mode;

    // Get constants from wp-config.php
    $config_constants = parse_wp_config_constants('wp-config.php');

    if (!isset($config_constants['WP_HOME'])) {
        output_error("WP_HOME constant not found in wp-config.php");
        return false;
    }

    // Evaluate WP_HOME constant (remove quotes)
    $expected_home = trim($config_constants['WP_HOME'], "'\"");

    // Evaluate WP_SITEURL constant (it might be a concatenation like WP_HOME . '/wp')
    $expected_siteurl = null;
    if (isset($config_constants['WP_SITEURL'])) {
        $siteurl_value = $config_constants['WP_SITEURL'];
        // If it's a concatenation, evaluate it by replacing WP_HOME with actual value
        if (str_contains((string)$siteurl_value, 'WP_HOME')) {
            // Replace WP_HOME with the actual value
            $evaluated = str_replace("WP_HOME", "'$expected_home'", (string)$siteurl_value);

            // Handle concatenation by splitting on the . operator and evaluating each part
            if (str_contains($evaluated, ' . ')) {
                // Split by concatenation operator
                $parts = explode(' . ', $evaluated);

                // Clean each part and concatenate
                $result_parts = [];
                foreach ($parts as $part) {
                    $part = trim($part);
                    // Remove surrounding quotes if they exist
                    $part = trim($part, "'\"");
                    $result_parts[] = $part;
                }

                $expected_siteurl = implode('', $result_parts);
            } else {
                // No concatenation, just remove quotes
                $expected_siteurl = trim($evaluated, "'\"");
            }
        } else {
            $expected_siteurl = trim($siteurl_value, "'\"");
        }
    } else {
        output_error("WP_SITEURL constant not found in wp-config.php");
        return false;
    }

    output_info("Expected from wp-config.php - Home: $expected_home, SiteURL: $expected_siteurl");

    // Connect to database to check current values
    $db_host = DB_HOST;
    $db_user = DB_USER;
    $db_password = DB_PASSWORD;
    $db_name = DB_NAME;

    $connection = @mysqli_connect($db_host, $db_user, $db_password, $db_name);
    if (!$connection) {
        output_error("Cannot connect to database to check URL consistency");
        return false;
    }

    // Check if options table exists (for fresh installations)
    $table_check = mysqli_query($connection, "SHOW TABLES LIKE 'wp_options'");
    if (mysqli_num_rows($table_check) === 0) {
        mysqli_close($connection);
        output_warning("WordPress options table not found. Skipping URL consistency check (fresh install)");
        return true;
    }

    // Get current home and siteurl from database
    $query = "SELECT option_name, option_value FROM wp_options WHERE option_name IN ('home', 'siteurl')";
    $result = mysqli_query($connection, $query);

    if (!$result) {
        mysqli_close($connection);
        output_error("Failed to query options table: " . mysqli_error($connection));
        return false;
    }

    $current_home = null;
    $current_siteurl = null;

    while ($row = mysqli_fetch_assoc($result)) {
        if ($row['option_name'] === 'home') {
            $current_home = $row['option_value'];
        } elseif ($row['option_name'] === 'siteurl') {
            $current_siteurl = $row['option_value'];
        }
    }

    mysqli_close($connection);

    // Check if we got both values
    if ($current_home === null || $current_siteurl === null) {
        output_warning("Home or SiteURL not found in database options table");
        return true; // Not a blocking error for fresh installs
    }

    output_info("Current in database - Home: $current_home, SiteURL: $current_siteurl");

    // Compare values
    $home_match = ($current_home === $expected_home);
    $siteurl_match = ($current_siteurl === $expected_siteurl);

    if ($home_match && $siteurl_match) {
        output_success("Database URLs are consistent with wp-config.php");
        return true;
    }

    // Report discrepancies
    if (!$home_match) {
        output_warning("Database home URL mismatch - DB: '$current_home', Config: '$expected_home'");
    }
    if (!$siteurl_match) {
        output_warning("Database siteurl mismatch - DB: '$current_siteurl', Config: '$expected_siteurl'");
    }

    // Fix mode - update database
    if ($mode === 'fix') {
        output_info("Fixing database URL inconsistencies...");

        $connection = @mysqli_connect($db_host, $db_user, $db_password, $db_name);
        if (!$connection) {
            output_error("Cannot connect to database to fix URL consistency");
            return false;
        }

        $updates_made = 0;

        if (!$home_match) {
            $update_query = "UPDATE wp_options SET option_value = '" . mysqli_real_escape_string($connection, $expected_home) . "' WHERE option_name = 'home'";
            if (mysqli_query($connection, $update_query)) {
                output_success("Updated database home URL to: $expected_home");
                $updates_made++;
            } else {
                output_error("Failed to update home URL: " . mysqli_error($connection));
            }
        }

        if (!$siteurl_match) {
            $update_query = "UPDATE wp_options SET option_value = '" . mysqli_real_escape_string($connection, $expected_siteurl) . "' WHERE option_name = 'siteurl'";
            if (mysqli_query($connection, $update_query)) {
                output_success("Updated database siteurl to: $expected_siteurl");
                $updates_made++;
            } else {
                output_error("Failed to update siteurl: " . mysqli_error($connection));
            }
        }

        mysqli_close($connection);

        if ($updates_made > 0) {
            output_success("Database URL consistency fixed");
            return true;
        } else {
            output_error("Failed to fix database URL consistency");
            return false;
        }
    }

    // Check mode - just report the issue
    output_error("Database URLs are inconsistent with wp-config.php. Run with --fix to update database.");
    return false;
}

/**
 * Composer requires these fields to be JSON objects, even when empty.
 * json_decode(..., true) turns an empty JSON object ("{}") into an empty PHP
 * array, and json_encode() then writes an empty array back out as "[]",
 * which fails Composer's schema validation ("Array value found, but an
 * object is required"). Force them back to objects before encoding.
 */
const COMPOSER_JSON_OBJECT_FIELDS = [
    'require', 'require-dev', 'scripts', 'scripts-descriptions',
    'extra', 'config', 'autoload', 'autoload-dev',
    'provide', 'replace', 'conflict', 'suggest', 'support',
];

function normalize_composer_json_object_fields(array $composer_data): array {
    foreach (COMPOSER_JSON_OBJECT_FIELDS as $field) {
        if (isset($composer_data[$field]) && is_array($composer_data[$field]) && empty($composer_data[$field])) {
            $composer_data[$field] = new stdClass();
        }
    }
    return $composer_data;
}

/**
 * Check and optionally fix johnpbloch/wordpress dependency in composer.json
 */
function check_composer_json($mode) {
    $composer_file = 'composer.json';
    if (!file_exists($composer_file)) {
        if ($mode === 'check') {
            output_error("composer.json not found.");
            exit(1);
        }
        // In fix mode, start with the sample file content
        $sample_file = 'composer.template.json';
        if (!file_exists($sample_file)) {
            output_error("composer.template.json not found. Cannot create composer.json.");
            exit(1);
        }
        output_warning("composer.json not found, creating from sample.");
        return json_decode(file_get_contents($sample_file), true);
    }

    $composer_data = json_decode(file_get_contents($composer_file), true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        output_error("Invalid composer.json format.");
        exit(1);
    }
    output_success("composer.json loaded successfully.");
    return $composer_data;
}

function check_wp_dependency($composer_data, $mode) {
    echo("checking wp dependency");
    if (!isset($composer_data['require']['johnpbloch/wordpress'])) {
        if ($mode === 'check') {
            output_error("WordPress dependency is missing from composer.json.");
        } else {
            $composer_data['require']['johnpbloch/wordpress'] = '*';
            output_success("Added johnpbloch/wordpress dependency.");
        }
    }else{
        output_success("johnpbloch/wordpress was ok");
    }
    return $composer_data;
}

const PRICORE_HOST = 'pricore.ocim.com';
const PRICORE_URL = 'https://pricore.ocim.com/jengo';
const REPMAN_HOST = 'jengo.repo.repman.io';

/**
 * Private jengo-agency packages come from Pricore.
 * - composer.json must point to Pricore (an old Repman entry is migrated in fix mode).
 * - The token lives in Composer's global auth.json, never in composer.json
 *   (composer.json sits in the web root and in git).
 */
function check_pricore($composer_data, $mode) {
    global $website_arg;

    // 1. Repository URL
    $has_pricore = false;
    $has_repman = false;
    foreach (($composer_data['repositories'] ?? []) as $i => $repo) {
        $url = is_array($repo) ? rtrim($repo['url'] ?? '', '/') : '';
        if ($url === PRICORE_URL) {
            $has_pricore = true;
        } elseif (str_contains($url, REPMAN_HOST)) {
            $has_repman = true;
            if ($mode === 'fix') {
                $composer_data['repositories'][$i]['url'] = PRICORE_URL;
                $has_pricore = true;
            }
        }
    }
    if ($has_repman) {
        $mode === 'fix'
            ? output_success("Repman repository replaced by Pricore.")
            : output_error("composer.json still uses Repman: run with --fix to switch to Pricore.");
    } elseif (!$has_pricore) {
        output_error("Pricore repository missing from composer.json.");
    } else {
        output_success("Pricore repository configured.");
    }

    // 2. No token in composer.json
    if (isset($composer_data['config']['http-basic'][REPMAN_HOST]) || isset($composer_data['config']['http-basic'][PRICORE_HOST])) {
        if ($mode === 'fix') {
            unset($composer_data['config']['http-basic'][REPMAN_HOST], $composer_data['config']['http-basic'][PRICORE_HOST]);
            if (empty($composer_data['config']['http-basic'])) {
                unset($composer_data['config']['http-basic']);
            }
            output_success("Registry token removed from composer.json (it belongs in the global auth.json).");
        } else {
            output_error("A registry token is stored in composer.json: run with --fix to remove it.");
        }
    }

    // 3. Token in the global auth.json
    $home = trim((string) shell_exec('composer config --global home 2>/dev/null'));
    $auth_file = $home . '/auth.json';
    $auth = is_file($auth_file) ? json_decode((string) file_get_contents($auth_file)) : new stdClass();
    if (!is_object($auth)) {
        output_error("Cannot read $auth_file.");
        return $composer_data;
    }
    $current = $auth->{'http-basic'}->{PRICORE_HOST}->password ?? '';
    if ($current !== '' && pricore_token_works($current)) {
        output_success("Pricore token configured and accepted.");
        return $composer_data;
    }
    output_error($current === '' ? "Pricore token not configured." : "Pricore token refused by Pricore.");
    if ($mode === 'check') {
        return $composer_data;
    }

    $is_interactive = is_interactive() && $website_arg === null;
    if ($is_interactive) {
        echo "Pricore token for this site (Pricore > Settings > Access tokens): ";
    }
    $token = $is_interactive ? trim((string) fgets(STDIN)) : (string) getenv('WP_SETUP_PRICORE_TOKEN');
    if ($token === '') {
        output_error("Pricore token not provided. Halting. Please set WP_SETUP_PRICORE_TOKEN or run interactively.");
        exit(1);
    }
    if (!pricore_token_works($token)) {
        output_error("Pricore refused this token. Halting.");
        exit(1);
    }
    if (!isset($auth->{'http-basic'}) || !is_object($auth->{'http-basic'})) {
        $auth->{'http-basic'} = new stdClass();
    }
    $auth->{'http-basic'}->{PRICORE_HOST} = ['username' => 'token', 'password' => $token];
    if (!is_dir($home)) {
        mkdir($home, 0700, true);
    }
    $old_umask = umask(0077);
    $written = file_put_contents($auth_file . '.tmp', json_encode($auth, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false
        && rename($auth_file . '.tmp', $auth_file);
    umask($old_umask);
    $written ? output_success("Pricore token saved in $auth_file.") : output_error("Could not write $auth_file.");

    return $composer_data;
}

function pricore_token_works(string $token): bool {
    $ch = curl_init(PRICORE_URL . '/packages.json');
    curl_setopt_array($ch, [
        CURLOPT_USERPWD => 'token:' . $token,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
    ]);
    curl_exec($ch);
    return curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
}

function check_repository($composer_data, $user_input, $mode) {
    $slug = $user_input['website_slug'] ?? null;
    $repo_slug = $user_input['website_repo_slug'] ?? null;
    $branch_name = $user_input['branch_name'] ?? null;

    if ($mode !== 'fix') {
        // In check mode, just report if placeholders are found
        $content = json_encode($composer_data);
        if (str_contains($content, '<website-slug>') || str_contains($content, '<website-repo-slug>')) {
            output_error("Repository placeholders found in composer.json.");
        } else {
            output_success("Repository configuration appears correct.");
        }
        return $composer_data;
    }

    // In fix mode, update values regardless of placeholders
    if ($slug) {
        $composer_data['name'] = $slug . '/root';
    }

    if ($repo_slug) {
        // Remove any old jengo-agency theme dependencies
        if (isset($composer_data['require'])) {
            foreach ($composer_data['require'] as $pkg => $ver) {
                if (preg_match('/^jengo-agency\//', $pkg)) {
                    unset($composer_data['require'][$pkg]);
                }
            }
        }

        // Add the new theme dependency
        $new_theme_pkg = 'jengo-agency/' . $repo_slug;
        $composer_data['require'][$new_theme_pkg] = $branch_name ? 'dev-' . $branch_name : 'dev-main';

        // Update repositories
        $repo_updated = false;
        if (isset($composer_data['repositories'])) {
            foreach ($composer_data['repositories'] as &$repo) {
                if (isset($repo['type']) && $repo['type'] === 'vcs' && isset($repo['url']) && str_contains((string)$repo['url'], 'jengo-agency')) {
                    $repo['url'] = 'git@github.com:jengo-agency/' . $repo_slug;
                    $repo_updated = true;
                    break;
                }
            }
        }

        if (!$repo_updated) {
            // If no existing VCS repo for jengo-agency was found, add a new one
            $composer_data['repositories'][] = [
                'type' => 'vcs',
                'url' => 'git@github.com:jengo-agency/' . $repo_slug
            ];
        }
    }

    output_success("Repository configuration updated based on user input.");
    return $composer_data;
}

/**
 * Check and optionally clean WordPress files from the root directory.
 */
function check_wp_files_clean($mode) {
    $found_files = [];
    foreach (WP_FILES_TO_CLEAN as $file) {
        if (file_exists($file) || is_dir($file)) {
            $found_files[] = $file;
        }
    }

    if (empty($found_files)) {
        output_success('WordPress files properly cleaned from root.');
        return ['status' => true, 'message' => 'Root directory is clean.'];
    }

    if ($mode === 'fix') {
        output_warning('Found WordPress files in root. Cleaning up...');
        $deleted_count = 0;
        foreach ($found_files as $file) {
            if (is_dir($file)) {
                remove_directory($file);
                output_info("Removed directory: $file");
                $deleted_count++;
            } elseif (file_exists($file)) {
                unlink($file);
                output_info("Removed file: $file");
                $deleted_count++;
            }
        }
        output_success("Cleaned up $deleted_count WordPress files/directories from the root.");
        return ['status' => true, 'message' => 'Cleaned up WordPress files from root.'];
    }

    // In check mode, just report the issue
    return [
        'status' => false,
        'critical' => true,
        'message' => 'Found WordPress files in root: ' . implode(', ', $found_files)
    ];
}


/**
 * Get current values from wp-config.php if it exists
 * Always uses safe temporary copy to avoid database connection issues
 */
function get_current_wp_config_values() {
    $constants = parse_wp_config_constants('wp-config.php');
    $values = ['WP_HOME' => null, 'WP_SITEURL' => null];
    if(isset($constants['WP_HOME'])) {
        $values['WP_HOME'] = trim($constants['WP_HOME'], "'\"");
    }
    if(isset($constants['WP_SITEURL'])) {
        $values['WP_SITEURL'] = trim($constants['WP_SITEURL'], "'\"");
    }
    return $values;
}

/**
 * Create a safe temporary copy of wp-config.php with dangerous includes commented out
 */

/**
 * Safely read wp-config.php values by creating a temporary copy
 * with wp-settings.php requirement commented out
 */

/**
 * Normalize domain by adding https:// if protocol is missing
 */
function normalize_domain($domain) {
    if (empty($domain)) {
        return 'https://example.com';
    }

    // Check if it already has a protocol
    if (preg_match('/^https?:\/\//i', $domain)) {
        return $domain;
    }

    // Add https:// by default
    return 'https://' . $domain;
}

/**
 * Extract slug from URL
 */
function extract_slug_from_url($url) {
    if (empty($url)) {
        return 'mywebsite';
    }

    // Remove protocol and www
    $url = preg_replace('/^https?:\/\//i', '', $url);
    $url = preg_replace('/^www\./i', '', $url);

    // Remove trailing slash and path
    $url = preg_replace('/\/.*$/', '', $url);

    // Extract domain without TLD
    $parts = explode('.', $url);
    if (count($parts) > 1) {
        // Remove TLD
        array_pop($parts);
        $slug = implode('-', $parts);
    } else {
        $slug = $url;
    }

    return sluggify($slug);
}

/**
 * Convert string to slug format
 */
function sluggify($string) {
    if (empty($string)) {
        return 'mywebsite';
    }

    // Convert to lowercase
    $string = strtolower($string);

    // Replace non-alphanumeric characters with dashes
    $string = preg_replace('/[^a-z0-9]/', '-', $string);

    // Remove multiple consecutive dashes
    $string = preg_replace('/-+/', '-', $string);

    // Remove leading/trailing dashes
    $string = trim($string, '-');

    // Ensure it's not empty
    if (empty($string)) {
        return 'mywebsite';
    }

    return $string;
}

/**
 * Checks and optionally fixes the root index.php file to bootstrap WordPress.
 */
function check_index_php($mode): bool {
    $root_index = 'index.php';
    $correct_path = '/wp/wp-blog-header.php';
    $is_ok = false;

    if (file_exists($root_index)) {
        $content = file_get_contents($root_index);
        if (str_contains($content, $correct_path)) {
            output_success("Root index.php is correctly configured.");
            $is_ok = true;
        } else {
            output_error("Root index.php is pointing to the wrong path.");
        }
    } else {
        output_error("Root index.php is missing.");
    }

    if (!$is_ok && $mode === 'fix') {
        output_warning("Attempting to fix root index.php...");

        // We can create a canonical index.php from scratch.
        $index_content = <<<EOT
<?php
/**
 * Front to the WordPress application. This file doesn't do anything, but loads
 * wp-blog-header.php which does and tells WordPress to load the theme.
 *
 * @package WordPress
 */

/**
 * Tells WordPress to load the WordPress theme and output it.
 *
 * @var bool
 */
define( 'WP_USE_THEMES', true );

/** Loads the WordPress Environment and Template */
require __DIR__ . '/wp/wp-blog-header.php';

EOT;
        file_put_contents($root_index, $index_content);
        output_success("Created/fixed root index.php to point to the correct WordPress bootstrap file.");
        return true; // Return true as we've fixed it.
    }

    return $is_ok;
}

/**
 * Fix themes and plugins cleanup
 */
function fix_themes_plugins() {
    $themes_dir = 'wp/wp-content/themes';
    $plugins_dir = 'wp/wp-content/plugins';

    if (is_dir($themes_dir)) {
        remove_directory_contents($themes_dir, ['.gitkeep']);
        output_success("Cleaned themes directory");
    }

    if (is_dir($plugins_dir)) {
        remove_directory_contents($plugins_dir, ['.gitkeep']);
        output_success("Cleaned plugins directory");
    }
}


/**
 * Run composer install to create /wp/ directory
 */
function run_composer_install() {
    output_info("Running composer install to create WordPress structure...");

    // Check if composer is available
    $composer_command = 'composer';
    if (!command_exists($composer_command)) {
        // Try alternative composer paths
        $composer_command = '/usr/local/bin/composer';
        if (!command_exists($composer_command)) {
            $composer_command = './composer.phar';
            if (!file_exists($composer_command)) {
                output_warning("Composer not found in PATH. Please run manually:");
                output_info("composer install --no-dev --optimize-autoloader");
                output_info("Or: php composer.phar install --no-dev --optimize-autoloader");
                return false;
            }
        }
    }

    // Run composer install
    output_info("Running composer command: $composer_command install --no-dev --optimize-autoloader");
    //$command = $composer_command . ' install -vvv --no-dev --optimize-autoloader 2>&1';
    $command = $composer_command . ' install -vvv --no-dev --optimize-autoloader';
    $output = [];
    $return_code = 0;
    exec($command, $output, $return_code);

    if ($return_code === 0) {
        output_success("Composer install completed successfully");
        if (is_dir('wp') && file_exists('wp/index.php')) {
            output_success("WordPress structure created in /wp/ directory");
            return true;
        } else {
            output_warning("Composer install completed but /wp/ directory not found as expected");
            return true; // Still return true as composer install succeeded
        }
    } else {
        output_error("Composer install failed with return code: $return_code");
        if (!empty($output)) {
            output_error("Composer output: " . implode("\n", $output));
        }
        output_info("You may need to run composer install manually.");
        return false;
    }
}

/**
 * Check if a command exists in the system
 */
function command_exists($command) {
    $which_command = "which $command 2>/dev/null";
    exec($which_command, $output, $return_code);
    return $return_code === 0;
}

/**
 * Recursively remove a directory
 */
function remove_directory($dir) {
    if (!is_dir($dir)) {
        return;
    }

    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        $path = $dir . '/' . $file;
        if (is_dir($path)) {
            remove_directory($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}

/**
 * Remove directory contents except specified files
 */
function remove_directory_contents($dir, $exclude = []) {
    if (!is_dir($dir)) {
        return;
    }

    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        if (!in_array($file, $exclude)) {
            $path = $dir . '/' . $file;
            if (is_dir($path)) {
                remove_directory($path);
            } else {
                unlink($path);
            }
        }
    }
}

/**
 * Check file and directory permissions for WordPress content
 */
function check_file_permissions($mode): bool {
    $issues_found = 0;

    // Directories to check (should be 755)
    $directories_to_check = [
        'wp-content',
        'wp-content/themes',
        'wp-content/plugins',
        'wp-content/uploads'
    ];

    foreach ($directories_to_check as $dir) {
        if (is_dir($dir)) {
            $perms = fileperms($dir) & 0777;
            if ($perms !== WP_DIR_PERMISSIONS) {
                output_warning("Directory permissions issue: $dir");
                output_warning("Current: " . sprintf('0%o', $perms) . " (should be " . sprintf('0%o', WP_DIR_PERMISSIONS) . ")");

                if ($mode === 'fix') {
                    if (chmod($dir, WP_DIR_PERMISSIONS)) {
                        output_success("Fixed permissions for: $dir");
                    } else {
                        output_error("Failed to fix permissions for: $dir");
                        $issues_found++;
                    }
                } else {
                    $issues_found++;
                }
            }
        } else if ($dir === 'wp-content/uploads') {
            // uploads directory may not exist yet, that's ok
            continue;
        } else {
            output_warning("Directory missing: $dir");
            if ($mode === 'fix') {
                if (mkdir($dir, WP_DIR_PERMISSIONS, true)) {
                    output_success("Created directory: $dir");
                } else {
                    output_error("Failed to create directory: $dir");
                    $issues_found++;
                }
            } else {
                $issues_found++;
            }
        }
    }

    if ($issues_found === 0) {
        output_success("All WordPress file permissions are correct");
        return true;
    } elseif ($mode === 'check') {
        output_error("File permission issues found (see warnings above)");
        return false;
    }

    // In fix mode, success if we fixed everything that could be fixed
    output_success("File permission check completed (issues resolved where possible)");
    return true;
}

/**
 * Check environment configuration (informational only)
 */
function check_environment_settings(): void {
    // Parse wp-config.php constants
    $constants = parse_wp_config_constants('wp-config.php');

    // Check WP_DEBUG setting
    if (isset($constants['WP_DEBUG'])) {
        $debug_value = strtolower(trim($constants['WP_DEBUG'], " \t\n\r\0\x0B'\""));
        if ($debug_value === 'true' || $debug_value === '1') {
            output_warning("WP_DEBUG is enabled - consider disabling in production");
            output_info("To disable: define('WP_DEBUG', false); in wp-config.php");
        } else {
            output_info("WP_DEBUG is disabled (production ready)");
        }
    } else {
        output_info("WP_DEBUG not explicitly set (defaults to false)");
    }

    // Check WP_ENVIRONMENT_TYPE setting
    if (isset($constants['WP_ENVIRONMENT_TYPE'])) {
        $env_type = clean_constant_value($constants['WP_ENVIRONMENT_TYPE']);
        output_info("WP_ENVIRONMENT_TYPE set to: $env_type");
        if ($env_type === 'production' && isset($constants['WP_DEBUG']) && strtolower(clean_constant_value($constants['WP_DEBUG'])) === 'true') {
            output_warning("WP_ENVIRONMENT_TYPE is 'production' but WP_DEBUG is enabled - inconsistency detected");
        }
    } else {
        output_info("WP_ENVIRONMENT_TYPE not set - consider adding for better environment detection");
        output_info("Recommended: define('WP_ENVIRONMENT_TYPE', 'production'); in wp-config.php");
    }

    // Additional informational checks could go here
    // - WordPress version
    // - PHP version compatibility
    // - etc.
}
