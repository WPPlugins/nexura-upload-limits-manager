=== Nexura Upload Limits Manager – Increase Maximum Upload File Size ===
Contributors: prokashsarker2026, nexurasecurity
Tags: increase upload limit, max upload file size, upload limit, large file upload, increase file size limit
Requires at least: 5.6
Tested up to: 7.2
Stable tag: 1.0.9
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Increase the maximum upload file size, memory and execution time. Chunked uploads let large files through even when the host upload limit is 2 MB.

== Description ==

**Nexura Upload Limits Manager** lets you increase the maximum upload file size in WordPress, raise the PHP memory limit and max execution time, and set an upload limit and storage quota for each user role or individual user.

Use it when the Media Library shows a low "Maximum upload file size", or when uploads fail with errors like these:

* "The uploaded file exceeds the upload_max_filesize directive in php.ini."
* "The link you followed has expired." (post_max_size reached while uploading a theme or plugin)
* "413 Request Entity Too Large" from Nginx or a CDN
* "Allowed memory size exhausted" while WordPress processes a large image

The chunked upload engine splits a large file into smaller pieces and sends them one at a time. That works around per-request limits such as `upload_max_filesize` and `post_max_size`, within your host's disk space and timeout.

> 💡 **Perfect for:** WooCommerce store owners, Video/Course creators (LMS), Photographers, Bloggers, Developers, and anyone tired of WordPress upload restrictions.

---

### 🚀 Key Features (Why Choose Nexura?)

* **Large File Uploads:** Splits big files into chunks so a single request stays under `upload_max_filesize` and `post_max_size`. The final file still has to fit on disk, and your host can block the upload for other reasons.
* **Upload Resume & Retry Support:** If your connection drops, Nexura will automatically retry the upload. If you need to restart the upload, it can resume compatible uploads using the same session exactly where they left off!
* **Increase PHP Limits in One Click:** Need to fix a quick timeout error? Easily extend your `memory_limit` and `max_execution_time` directly from the admin dashboard.
* **Role & Individual Storage Quotas:** Set absolute disk space limits (e.g., 500MB max storage) or single-file upload limits for specific user roles (Authors, Editors) or even custom individual users.
* **Concurrent Quota Protection:** Quota checks account for uploads that are still in progress, so overlapping uploads cannot skip a storage limit.
* **Media Storage Analytics:** A donut chart of Media Library storage, grouped as JPG, PNG, WebP, AVIF, GIF, PDF, ZIP, SVG, video, audio, and others.
* **Smart Garbage Collection:** Automatic background cleanup of abandoned, failed, or expired upload sessions, keeping your server storage clean and optimized.
* **Admin-Only Scripts:** Settings and the chunk uploader load in wp-admin. The plugin does not add scripts or styles to the public site, and it does not send upload data to an external service.

---

### How It Works

1. **Server Override:** Where the host allows it, the plugin writes `upload_max_filesize`, `post_max_size`, `memory_limit`, and `max_execution_time` to `.htaccess` or `.user.ini`.
2. **Chunked Upload:** For a file above the chunk size, the browser slices it and the plugin receives each chunk, checks it against the user's quota, and stores it. After every chunk has arrived, the plugin merges the file and passes that complete file to WordPress.
3. **Usage Tracking:** Each attachment is recorded in `nexura_upload_logs`, with a short-lived cache, so quota checks do not rescan the uploads folder on every request.

---

### 🎯 Who Is This Plugin For?

* **WooCommerce Store Owners:** Easily import massive product CSV files or high-resolution product catalogs.
* **Photographers & Videographers:** Upload large RAW, PSD, or HD video files securely.
* **LMS Admins (LearnDash, TutorLMS):** Upload large course videos and PDF resources effortlessly.
* **Developers & Agencies:** Deploy large themes, plugin ZIPs, or site migration backups that exceed default limits.

---

### 🔐 Privacy & Security

This plugin does **not** collect, store, or transmit personal data to an external service. Quotas, logs, and temporary chunks stay in your WordPress database and on your server.

---

== Installation ==

1. Upload the `nexura-upload-limits-manager` directory to `/wp-content/plugins/`, or install directly from the WordPress Plugin Directory via **Plugins → Add New**.
2. Activate the plugin through the **Plugins** menu.
3. Navigate to **Upload Manager** in your WordPress admin sidebar.
4. Set your desired **Global Upload Limit**, **PHP Memory Limit**, and **Max Execution Time**.
5. Open the **Role-Based Limit** tab to set a quota for a role, or the **User Quotas** tab to set a quota for one user.
6. Simply upload your large files via the WordPress Media Library. The Chunked Engine will automatically activate for massive files!

== Frequently Asked Questions ==

= How do I increase the maximum upload file size in WordPress? =
Install and activate the plugin, open **Upload Manager → Global Limit**, pick a size such as 512 MB or 2 GB, and save. The Media Library then shows the new maximum upload file size. Files larger than your host's PHP limit are sent in chunks, so you do not have to edit php.ini.

= Does it work with the block editor, theme and plugin uploads? =
Yes. Media Library, block editor (Gutenberg), theme ZIP, and plugin ZIP uploads all use the chunked uploader. It supports the browser-side image processing added in WordPress 7.1 and 7.2.

= How does the Chunked Upload engine work? =
When a file is larger than the chunk size, Nexura splits it in the browser before upload. Each chunk is at most 512 KB, and smaller when the server's post limit is lower, so it also fits under a 1 MB Nginx or CDN body limit. The chunks are sent one by one. After the last chunk arrives, Nexura merges them into the original file and hands that file to WordPress.

= Can I upload a massive video file on cheap shared hosting? =
Chunking keeps each request small, so a low `upload_max_filesize` does not have to block the whole file. The upload can still fail if the host limits disk space, request time, or the web server body size (for example Nginx `client_max_body_size`).

= What happens if my internet disconnects during a huge upload? =
The plugin features retry mechanics and upload resume support. If the upload drops, you can often drag and drop the exact same file into the Media Library again to resume compatible uploads using the same upload session.

= How do Role-based Storage Quotas work? =
You can assign specific maximum file upload sizes and total storage quotas for each WordPress user role (e.g., Authors can upload a max of 10MB per file and are limited to 500MB of total storage). Once a user reaches their assigned quota, they cannot upload any more files until they free up space.

= What happens when I uninstall the plugin? =
Nexura follows strict WordPress clean-up standards. Upon uninstallation, it safely removes all its custom database tables, transient caches, user metadata, and temporary upload directories, leaving your server completely clean.

= Will this plugin slow down my website? =
The public site does not load this plugin's scripts or styles. Chunk uploads and quota checks run in wp-admin and on the logged-in upload request.

== Screenshots ==

1. **Upload Manager Dashboard:** View a complete audit of your WordPress PHP configuration and configure Global Limits.
2. **Media Storage Analytics:** Storage grouped as JPG, PNG, PDF, ZIP, SVG, and Others.
3. **User Quotas:** Assign specific maximum upload limits and storage caps for user roles or individual users.


== Changelog ==

= 1.0.9 =
* Fix: Large images uploaded from the block editor, and from the Media Library in WordPress 7.2, no longer get their thumbnail sizes made twice. The plugin now respects WordPress's browser-side image processing (generate_sub_sizes / convert_format).
* Fix: Only the media create request is split into parts. The /sideload, /finalize and /edit requests used by WordPress 7.1+ go straight to WordPress.
* Fix: Storage usage now counts every thumbnail size, including the sizes WordPress 7.1+ adds after upload.
* Fix: Stuck chunk locks and expired upload sessions are detected correctly when the database time zone is not UTC.
* Fix: The plugin no longer lowers memory_limit or max_execution_time when the server already allows more.
* Fix: System Status reads RAM on Windows servers where wmic has been removed. It uses PowerShell (CIM) and falls back to wmic.
* Uninstall also removes the plugin's temporary upload transients.

= 1.0.8 =
* Compatibility: Tested up to WordPress 7.2 and updated admin JavaScript for jQuery 4 readiness.

= 1.0.7 =
* Fix: Media Library uploads of JPG and PNG no longer fail with "Sorry, you are not allowed to upload this file type." Chunks are assembled before WordPress checks the file.
* Fix: Plugin, theme, and block-editor uploads no longer fail with "This part is too large for the server" after the first part. WordPress was sending the chunk size as text, so later parts contained the rest of the file.

Older versions are listed in changelog.txt.

== Upgrade Notice ==

= 1.0.9 =
WordPress 7.2 media upload fixes, correct storage usage, and safer PHP limits. Recommended for all users.
