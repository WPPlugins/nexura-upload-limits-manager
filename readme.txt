=== Nexura Upload Limits Manager – Increase Maximum Upload File Size ===
Contributors: prokashsarker2026, nexurasecurity
Tags: upload limit, max upload size, file upload, memory limit, execution time
Requires at least: 5.6
Tested up to: 7.1
Stable tag: 1.0.2
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Increase WordPress upload file size, PHP memory limit & execution time. Role-based limits, storage analytics & server health audit. No coding needed.

== Description ==

**Nexura Upload Limits Manager – Increase Maximum Upload File Size** is the ultimate lightweight utility plugin that enables website administrators to easily bypass default server upload restrictions. If you are struggling with errors like "upload_max_filesize exceeded", "Allowed memory size exhausted", or "Maximum execution time exceeded", this plugin is your one-click solution. 

Increase your WordPress **maximum file upload size**, **PHP memory limit**, and **maximum execution time** directly from your admin dashboard — without touching complex server configuration files manually.

Whether you are uploading large media files, HD videos, Elementor template kits, WooCommerce product CSVs, All-in-One WP Migration backups, zip archives, themes, or plugins, this plugin automatically optimizes your `upload_max_filesize`, `post_max_size`, `memory_limit`, and `max_execution_time` directives in your `.htaccess`, `.user.ini`, and `php.ini` files to ensure smooth, error-free uploads every time.

> 💡 **Perfect for:** bloggers, photographers, developers, WooCommerce store owners, LMS site admins, and anyone who regularly uploads large files to WordPress.

---

### 🚀 Key Features

* **Increase Max Upload File Size:** Set custom maximum file upload limits (e.g., 64MB, 128MB, 256MB, 512MB, 1GB, 2GB, 5GB+) with a single click.
* **Fix Upload Timeout Errors:** Prevent "Maximum execution time exceeded" errors by extending `max_execution_time` directly from the admin panel.
* **Fix PHP Memory Limit Errors:** Resolve "Allowed memory size of bytes exhausted" errors during high-resolution image uploads or large CSV/data imports.
* **Role-Based Upload Limits:** Assign custom upload size restrictions based on WordPress user roles — Administrator, Editor, Author, and Contributor.
* **Real-Time Disk Storage Analytics:** Visual chart dashboard displaying live server storage usage breakdown for Images, Videos, Audio, Documents, and Archives.
* **Server Health & Directive Audit:** Instantly review live server PHP configurations including `upload_max_filesize`, `post_max_size`, `memory_limit`, and `max_execution_time`.
* **Multi-Method PHP Override:** Intelligently applies limits via `.htaccess`, `.user.ini`, `php.ini`, and PHP runtime filters — maximizing compatibility across all hosting environments.
* **100% Lightweight & Secure:** Zero bloat, no external HTTP calls, fast admin execution, and fully compliant with WordPress coding and security standards.
* **WordPress 7.1 Compatible:** Tested and verified on the latest WordPress releases for rock-solid reliability.

---

### 🎯 Who Is This Plugin For?

* **WordPress Site Owners** struggling with the default 2MB or 8MB upload limit.
* **WooCommerce Store Owners** importing large product CSV files or uploading high-resolution product images.
* **Photographers & Videographers** uploading large RAW, PSD, or HD video files to their media library.
* **Developers & Agencies** deploying themes, plugin ZIPs, or site migration backups that exceed default server limits.
* **LMS Admins** uploading large course videos and PDF documents.
* **Bloggers** working with high-quality images and downloadable content.

---

### 🔐 Privacy & Security

This plugin does **not** collect, store, or transmit any personal data. It operates entirely within your WordPress admin panel and does not make any external HTTP requests.

---

== Installation ==

1. Upload the `nexura-upload-limits-manager` directory to `/wp-content/plugins/`, or install directly from the WordPress Plugin Directory via **Plugins → Add New**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Navigate to **Upload Manager** in the WordPress admin sidebar.
4. Set your desired **Global Upload Limit**, **PHP Memory Limit**, and **Max Execution Time**.
5. Optionally configure **Role-Based Limits** for fine-grained control per user role.
6. Click **Save Settings** — done! Your new limits are applied immediately.

== Frequently Asked Questions ==

= How does this plugin increase the WordPress upload limit? =
The plugin dynamically writes and updates PHP server directives in `.htaccess`, `.user.ini`, and `php.ini` files and also applies PHP runtime filters (`wp_handle_upload`, `upload_size_limit`) to increase `upload_max_filesize` and `post_max_size`. It uses a multi-method approach to ensure the limits are applied on virtually any hosting environment.

= What is the maximum upload file size I can set? =
There is no hard limit set by this plugin. You can set values such as 64MB, 128MB, 256MB, 512MB, 1GB, 2GB, or even 5GB+. However, your actual maximum is ultimately determined by your hosting provider's server-level caps.

= What if my hosting provider blocks php.ini or .htaccess overrides? =
Some managed WordPress hosts (e.g., WP Engine, Kinsta, Flywheel) enforce strict server-level caps that cannot be overridden by plugins. If the settings do not apply automatically, please contact your hosting provider and request them to increase your server-level PHP limits (`upload_max_filesize`, `post_max_size`, `memory_limit`).

= Will this plugin slow down my website? =
Absolutely not. The plugin is strictly optimized to run **only within the WordPress admin panel**. It has zero impact on your front-end website speed or performance scores (GTmetrix, PageSpeed Insights, etc.).

= Is this plugin compatible with WooCommerce, Elementor, Divi, and WPML? =
Yes. The plugin is fully compatible with popular plugins including WooCommerce, Elementor, Divi, WPML, All-in-One WP Migration, UpdraftPlus, and any other plugin that relies on WordPress's native upload handling.

= Does this plugin support WordPress Multisite? =
Single-site installations are fully supported and tested. Multisite support is planned for a future release.

= Is this plugin GDPR compliant? =
Yes. This plugin does not collect, process, or transmit any personally identifiable information (PII). It is fully GDPR compliant.

= How do I check my current upload limit after installing the plugin? =
After activating the plugin, go to **Upload Manager → Server Status** in your WordPress admin panel. You will see a live audit of all current PHP directives including `upload_max_filesize`, `post_max_size`, `memory_limit`, and `max_execution_time`.

= Does the plugin work on shared hosting? =
Yes! The plugin is specifically designed to work with shared hosting environments like Hostinger, Bluehost, SiteGround, NameCheap, GoDaddy, and DreamHost by using multiple override methods automatically.

= What happens when I uninstall the plugin? =
When the plugin is uninstalled, it cleanly removes all custom entries it added to `.htaccess` and `.user.ini` files, restoring them to their previous state. No database pollution or orphaned settings are left behind.

== Screenshots ==

1. **Role-Based Limits:** Assign specific maximum upload file size restrictions based on different WordPress user roles.
2. **System Status:** View a complete audit of your WordPress installation and server PHP configuration settings.
3. **Global Limits:** Easily increase your site-wide maximum upload file size, execution time, and memory limit from a simple dropdown.

== Changelog ==

= 1.0.2 =
* Fix: Prevented 500 Internal Server Error when writing to `.htaccess` on non-Apache PHP handlers (e.g., Nginx, PHP-FPM, CGI).
* Fix: Role-based upload limits now properly apply the maximum allowed limit for users with multiple roles.
* Fix: Resolved incorrect role slug translation logic in the admin UI table.
* Enhancement: Added admin notices to gracefully handle and warn users when `.htaccess` or `.user.ini` lacks write permissions.
* Enhancement: Refactored bulk media sync queries in Activity Logger to fully comply with WordPress database preparation standards.
* Compatibility: Verified full compatibility with WordPress 7.1.

= 1.0.1 =
* Confirmed full compatibility with WordPress 7.0.
* Expanded SEO metadata, tags, and description for improved WordPress.org discoverability.
* Enriched FAQ section with hosting-specific guidance and GDPR compliance notes.
* Rebranded plugin name and slug for WordPress.org repository compliance.
* Refactored admin asset enqueueing for enhanced performance and compatibility.

= 1.0.0 =
* Initial stable release for WordPress.org repository.
* Global upload size control, PHP memory limit override, and execution time management.
* Role-based upload limit assignments for all default WordPress user roles.
* Real-time server storage analytics dashboard with visual chart breakdown.
* Server health and PHP directive audit panel.
