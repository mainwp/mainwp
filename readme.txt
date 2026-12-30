=== MainWP Dashboard: Self-Hosted WordPress Management, Backups & MCP ===
Contributors: mainwp
Tags: manage multiple WordPress sites, update, backups, uptime monitoring, mcp
Author: mainwp
Author URI: https://mainwp.com
Plugin URI: https://mainwp.com
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 6.5.5
License: GPLv3 or later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Manage multiple WordPress sites from your own server. Run free bulk updates, built-in backups, uptime monitoring, client tracking, AI, and MCP.

== Description ==

Updating plugins, themes, and WordPress core across client sites one login at a time eats into every week. [MainWP Dashboard](https://mainwp.com/) puts every WordPress site you maintain in one self-hosted control center, so WordPress professionals and agencies save hours on weekly WordPress maintenance and protect care-plan margins without per-site SaaS fees.

The free MainWP Core pairs two open-source plugins: **MainWP Dashboard** runs on a dedicated WordPress site you control, and **[MainWP Child](https://wordpress.org/plugins/mainwp-child/)** runs on each site you manage. There is no site cap, and your site lists, client profiles, cost entries, and activity logs stay in your own WordPress database.

Over 20,000 MainWP Dashboards manage over 700,000 child sites, and MainWP holds a 4.9-star rating from over 2,300 reviews on WordPress.org.

= What You Get in the Free MainWP Core =

* **Centralized updates and Safe Updates:** Run bulk or per-site updates for WordPress core, plugins, themes, and translations, including premium plugins. Automate trusted updates, review plugin and theme change history, ignore specific updates, spot abandoned items, roll back plugin and theme updates automatically if one hits an error, and require a recent backup before updates run from Manage Sites, Updates, Plugins, or Themes.
* **Daily site management:** Log in to any child site's WP Admin in one click without typing a password, and manage plugins, themes, users, posts, and pages across your network. Organize sites with tags, reconnect accessible disconnected sites from the Connection Status widget, and jump to pages or sites with the **Command Palette** (`Command + K` / `Ctrl + K`).
* **Built-In Backups and API Backups:** Schedule or run full, database-only, files-only, and incremental WordPress backups without a separate backup plugin, and keep copies on your MainWP Dashboard server (including a mounted local path), S3-compatible storage (including Amazon S3, Wasabi, and Backblaze B2), Google Cloud Storage, Dropbox, pCloud (US and EU), or SFTP with optional archive encryption. Weekly **Test Restore** verifies each site's newest backup, **Roll Back** undoes a restore from its safety backup, and **MainWP API Backups** triggers host-level backups on cPanel, Plesk, Kinsta, Cloudways, GridPane, Vultr, Akamai (Linode), and DigitalOcean.
* **Uptime and Site Health monitoring:** Run built-in uptime monitoring directly from your MainWP Dashboard with HTTP(s), Ping, or Keyword monitors on intervals from 5 minutes to 24 hours. Receive down and recovery email alerts, track WordPress Site Health, and run post-update HTTP checks.
* **Client profiles and Cost Tracker:** Organize sites under client profiles with contacts, notes, custom fields, tags, CSV import, and one-click client suspension. Track recurring subscriptions and one-time hosting, plugin, theme, and service expenses in **Cost Tracker**, review monthly and yearly totals plus upcoming renewals in Cost Summary charts, and export chart data as SVG, PNG, or CSV.
* **Network Activity and Dashboard Insights:** Audit actions taken in your MainWP Dashboard and directly in each child site's WP Admin (Non-MainWP Changes). Filter events by site, user, source, date, or **MainWP MCP** activity, save filters as segments, and view summaries plus MainWP Assistant usage in Dashboard Insights.
* **Automation, APIs, and appearance:** Script workflows with MainWP REST API v2, `wp mainwp` WP-CLI commands, the free, open-source [MainWP Control](https://mainwp.com/mainwp-tools/mainwp-control/) CLI, and over 1,000 hooks and filters. Switch between Light, Dark, and System appearance modes and arrange widgets to fit your workflow.

= Built-In AI: MainWP Assistant, MainWP MCP, and Knowledge =

Put AI assistants to work across your connected WordPress sites from your MainWP Dashboard while you stay in charge of every change. Built into the free MainWP Core in Dashboard 6.5, with no extra plugins required on your child sites:

* **MainWP Assistant (in-Dashboard AI chat):** Open the built-in chat panel from **Assistant** in your sidebar, the Support modal, or the Command Palette. **Docs** mode answers MainWP questions from official documentation with no AI key, and **Sites** mode works with your connected sites through your ChatGPT plan or AI provider key, starting in Read Only mode with confirmation prompts, protected tags, and daily spend limits.
* **MainWP MCP (WordPress MCP server and direct connections):** Your Dashboard registers over 100 core abilities with the WordPress Abilities API. Connect apps such as claude.ai, ChatGPT, Claude Code, Cursor, and VS Code directly to your Dashboard over OAuth 2.1 under **AI > MainWP MCP > Connect an app** with no local install and no MainWP service in between, or run the free, open-source local [MainWP MCP](https://mainwp.com/mainwp-tools/mainwp-mcp/) server for private Dashboards.
* **MainWP Knowledge:** Save Agency, Client, and Site standards (Context, Skills, and Memory) in your Dashboard so AI assistants load your rules before planning, while AI-written records wait on the **Review** tab for your approval.

Explore workflows and safety controls on [MainWP AI](https://mainwp.com/mainwp-ai/).

= Privacy, Open Source, and Data Ownership =

Your MainWP Dashboard runs on your own WordPress site rather than a third-party SaaS server, keeping site lists, client profiles, cost entries, and activity logs in your own database. The free MainWP Dashboard and MainWP Child plugins include no telemetry or tracking by default. Review the [MainWP Plugin Privacy Policy](https://mainwp.com/privacy-policy/mainwp-plugin-privacy-policy/) and [Privacy & Data Handling](https://docs.mainwp.com/getting-started/are-you-guys-watching-what-i-am-doing) for full details.

[MainWP Dashboard](https://github.com/mainwp/mainwp), [MainWP Child](https://github.com/mainwp/mainwp-child), [MainWP MCP](https://github.com/mainwp/mainwp-mcp), and [MainWP Control](https://github.com/mainwp/mainwp-control) are open source under the GPL on GitHub so you can inspect the code. When you enable optional cloud backup storage, an external AI provider, or MainWP Assistant Docs mode (which sends MainWP documentation questions to the MainWP documentation service), requests go directly to the service you choose under its terms.

= How MainWP Stays Free: Core, Essentials, and Pro =

The free MainWP Core stays free for unlimited WordPress sites, whether you manage 5 sites or 500+. See every included feature on [MainWP Core Features](https://mainwp.com/mainwp-free-features/).

* **MainWP Essentials (free add-ons):** Over 10 free MainWP add-ons extend your MainWP Dashboard with a free MainWP.com account, including Vulnerability Checker, Jetpack Protect, Patchstack, MainWP Sucuri, BackWPup, UpdraftPlus, Custom Dashboard, Dashboard Lock, and Early Access.
* **[MainWP Pro](https://mainwp.com/signup/) Integrations (flat-rate paid plan):** Connect third-party tools you already use, such as Wordfence, Solid Security, WP Rocket, WP Staging, MainWP Cache Control, Yoast SEO, Google Analytics, Matomo, Fathom, Google Search Console, and Pressable.
* **[MainWP Pro](https://mainwp.com/signup/) Extensions (flat-rate paid plan):** MainWP-built add-ons for agencies and growing teams, including MainWP Pro Reports (scheduled branded client reports), MainWP White Label, MainWP Team Control, MainWP Clone, MainWP Maintenance, MainWP Code Snippets, and MainWP SSL Monitor. One flat plan covers unlimited sites, over 30 premium add-ons, and priority ticket support.

Browse the catalog on [MainWP Add-ons](https://mainwp.com/mainwp-add-ons/) and compare plans on [MainWP Core vs Pro](https://mainwp.com/free-vs-pro/).

= Get Started =

Install MainWP Dashboard on a dedicated WordPress site, add [MainWP Child](https://wordpress.org/plugins/mainwp-child/) to each site you manage, and follow the [MainWP installation overview](https://mainwp.com/install-mainwp/) or the [Getting Started with MainWP guide](https://docs.mainwp.com/getting-started/get-started-with-mainwp).

== Installation ==

= Single-site WordPress installation recommended =

MainWP Dashboard is built and tested for standard single-site WordPress installations. Running it on its own dedicated single-site WordPress install keeps your MainWP Dashboard isolated from active client sites, multisite networks, and plugin conflicts.

1. **Prepare a dedicated WordPress site:** Set up a fresh single-site WordPress install on a subdomain (such as `manage.yourdomain.com`), a separate domain, or a [local WordPress development environment](https://make.wordpress.org/core/handbook/tutorials/installing-a-local-server/). Your Dashboard site requires WordPress 6.2 or later and PHP 8.3 or later (WordPress 6.9 or later over HTTPS for the Abilities API and MainWP MCP; WordPress 7.0 or later for MainWP Assistant Sites mode).
2. **Install MainWP Dashboard:** Search for **MainWP Dashboard** under **Plugins > Add New Plugin** in WP Admin, or upload the plugin folder to `/wp-content/plugins/`.
3. **Activate and run setup:** Activate **MainWP Dashboard** from the **Plugins** menu and follow the Quick Setup Wizard.
4. **Connect your first child site:** Install and activate [MainWP Child](https://wordpress.org/plugins/mainwp-child/) on a WordPress site you manage, then connect it to your Dashboard ([Add a Site to Your Dashboard](https://docs.mainwp.com/getting-started/get-started-with-mainwp#add-a-site-to-your-dashboard)).
5. **Configure settings:** Review your update, backup, monitoring, and notification preferences ([MainWP Dashboard Settings](https://docs.mainwp.com/sites/management/mainwp-dashboard-settings)).

== Frequently Asked Questions ==

= How is MainWP different from SaaS WordPress management tools? =

MainWP is self-hosted and free for unlimited sites. Instead of paying per-site fees or keeping client records on a hosted platform such as ManageWP, WP Remote, or WP Umbrella, you run your MainWP Dashboard on your own WordPress install. MainWP Dashboard, MainWP Child, MainWP MCP, and MainWP Control are open source under the GPL on GitHub, and your Dashboard extends through hooks, filters, WP-CLI, REST API v2, and optional add-ons.

= How does MainWP secure connections to my client sites? =

Initial site setup verifies through administrator password authentication (used during initial setup and kept off your MainWP Dashboard and MainWP.com) or a Unique Security ID, or both. After connection, a per-site OpenSSL key pair signs requests between your Dashboard and each child site (defaulting to SHA256), with HTTPS encrypting traffic in transit. Unconnected MainWP Child installs auto-deactivate after 20 minutes by default. See [How Secure Is MainWP](https://mainwp.com/how-secure-is-mainwp/) and [MainWP Connection Security](https://docs.mainwp.com/advanced/miscellaneous/mainwp-connection-security).

= Can MainWP run bulk updates for WordPress core, plugins, themes, and translations? =

Yes. Your MainWP Dashboard runs bulk or per-site updates for WordPress core, plugins, themes, and translations, including premium plugins. Trusted items can update automatically, Safe Updates restore the previous plugin or theme version automatically if an update hits an error (WordPress 6.3 or later), and a backup check can hold updates until a recent backup exists.

= How does MainWP handle WordPress site backups? =

The free MainWP Core includes **Built-In Backups** for scheduled and on-demand full, database-only, files-only, and incremental backups without a separate backup plugin. Backups support retention rules, optional archive encryption before remote upload, bulk backup deletion, weekly **Test Restore**, and safety-backup cleanup from Restore History once you verify a restored site (requires MainWP Child 6.5).

MainWP Core also includes **MainWP API Backups** for host-level backups, and free add-ons connect BackWPup, UpdraftPlus, WP Time Capsule, Solid Backups, and WPvivid. See the [Built-In Backups guide](https://docs.mainwp.com/sites/backups/manage-backups).

= What security features come with MainWP Core vs. add-ons? =

The free MainWP Core helps you keep WordPress core, plugins, and themes patched quickly, runs basic built-in Site Hardening Checks across connected sites, and logs direct child-site changes in Network Activity.

For vulnerability detection, malware scanning, and security plugin management, free Essentials and third-party add-ons integrate MainWP Vulnerability Checker, Jetpack Protect, Patchstack, MainWP Sucuri, and Security Ninja. MainWP Pro adds integrations for Wordfence, Solid Security, Jetpack Scan, and Virusdie.

= How does MainWP help with client management? =

The free MainWP Core includes Client Management for client profiles (contacts, notes, and custom fields), site assignments, tags, CSV import, and suspending all of a client's sites in one action. Scheduled, branded client reports are added by **MainWP Pro Reports** in MainWP Pro.

= What does the built-in Cost Tracker do? =

Cost Tracker is built into the free MainWP Core to track your site and client expenses in one place:

* Record recurring subscriptions and one-time (lifetime) costs for hosting, plugins, themes, and services
* Assign each cost to sites, clients, or tags in default or custom categories and payment methods
* Review monthly and yearly totals, category breakdowns, upcoming renewals, and payment left for this month in **Cost Summary**
* Export Cost Summary chart data as SVG, PNG, or CSV
* Filter costs, save filter segments, and import entries from CSV

Automated subscription expiration email alerts are added by **MainWP Cost Tracker Assistant** in MainWP Pro.

= How do MainWP Assistant and MainWP MCP work with AI tools? =

**MainWP Assistant** is built into your MainWP Dashboard in version 6.5. Docs mode answers MainWP questions with no AI key, and Sites mode (WordPress 7.0 or later) works with your connected sites using your ChatGPT plan or AI provider key, starting in Read Only mode with confirmation prompts, protected tags, and daily spend limits.

**MainWP MCP** exposes over 100 core abilities on WordPress 6.9 or later over HTTPS. Connect supported apps directly over OAuth 2.1 under **AI > MainWP MCP > Connect an app** with no local install and no MainWP service in between, or run the free, open-source local MCP server for private Dashboards.

**MainWP Knowledge** stores Agency, Client, and Site standards that assistants load before planning, while AI-written records wait on the **Review** tab for your approval. See [MainWP AI](https://mainwp.com/mainwp-ai/).

= Can I manage WordPress sites hosted on different servers or providers? =

Yes. MainWP manages WordPress sites across different hosts and servers as long as your MainWP Dashboard can reach each connected child site.

= Why do large backups take a long time to finish, and how should I configure cron? =

Your MainWP Dashboard drives Built-In Backups from WP-Cron in one-minute slices, and WP-Cron runs when your Dashboard receives requests. On a low-traffic Dashboard, keep **Use WP Cron** enabled, set `DISABLE_WP_CRON` in `wp-config.php`, and add a system cron job that calls `wp-cron.php` every minute. If you call scripts in MainWP's `cron` folder over HTTP instead, include the cron security key shown under **MainWP > Info > Cron Schedules**, which also shows when the `Run backup steps` slice job last ran. See [Manage WP Cron on a Low-Traffic MainWP Dashboard](https://docs.mainwp.com/customization/manage-wp-cron-on-low-traffic-mainwp-dashboard) and [Cron Key for HTTP Cron Calls](https://docs.mainwp.com/customization/cron-key-for-http-cron-calls).

= I have a feature idea for MainWP. Where should I share it? =

Submit ideas and vote on community requests on [MainWP Voice](https://voice.mainwp.com/).

= Where can I read more pre-installation questions? =

Read our full [MainWP Pre-install FAQ](https://docs.mainwp.com/getting-started/pre-install-faq) for hosting, licensing, and setup details.

= Where do I report security bugs found in this plugin? =

Report security bugs found in the source code of the MainWP plugin through the [Patchstack Vulnerability Disclosure Program](https://patchstack.com/database/vdp/9e5fb39c-dd7e-4c6b-a871-c6a046430f0f). The Patchstack team assists with verification, CVE assignment, and developer notification.

= How do you pronounce MainWP? =

MainWP is pronounced as the word "Main" followed by the letters "WP" ("double-u pee"): **Main + WP = MainWP** (`/ˈmeɪn ˈdʌbəl juː ˈpiː/`).

== Screenshots ==

1. Sites - Operations
2. Sites - Manage Sites
3. Sites - Add a New Site
4. Sites - Dark Mode - Manage Sites
5. Sites - Manage Plugins
6. Sites - Manage Posts
7. Sites - Manage Updates
8. Clients - Manage Clients
9. Cost Tracker - Cost Summary
10. Cost Tracker - Manage Costs
11. Dashboard Insights

== Changelog ==

= 6.5.5 - 12-30-2026 =

* Security: Improved content validation when editing child site posts in the Dashboard.

= 6.5.4 - 12-28-2026 =

* Security: Strengthened validation of content loaded from connected sites in the Dashboard editor.

= 6.5.3 - 12-22-2026 =

* Security: Fixed an escaping issue in Dashboard tooltips. Thanks to Aaron - WellKnown for reporting it.

= 6.5.2 - 12-03-2026 =

* Added: Test Restore can use an empty database created in your hosting control panel. Enter its name in the Built-In Backups settings when your host restricts database creation.
* Fixed: Large backup archives can download in smaller parts on hosts that limit the size of a single response.
* Fixed: Interrupted backup downloads can resume sooner from the partial file already on the Dashboard.
* Fixed: Back Up Now shows the progress of the archive transfer and marks the backup complete once the Dashboard saves the snapshot.
* Fixed: Backup history now shows why a backup stalled and identifies downloads that stopped because the transfer was too slow.
* Fixed: Corrected PHP and WordPress compatibility warnings when updating or activating plugins.
* Fixed: The REST API returns the full list of pending updates. API clients can filter the list to connected sites to match the Overview counts.
* Updated: When deleting a backup task, you can preview the snapshots and cloud copies affected and see whether deletion is in progress, finished, or stopped.
* Updated: Downloading an archive from the legacy Backups panel now requires current permission to access the site and download its backups.

= 6.5.1 - 11-25-2026 =

* Fixed: Logging in through WordPress now respects the requested destination or custom login redirect.
* Fixed: Manage Users can list and filter users when a connected site has missing or incomplete cached user data.
* Fixed: Cost Tracker excludes subscriptions without a renewal date from upcoming renewals.
* Updated: Refined packaging rules to exclude development-only files.
* Updated: Refreshed the plugin description, installation instructions, and frequently asked questions.

= 6.5 - 11-17-2026 =

* Added: Introduced "MainWP Assistant" with "Docs" mode for questions about MainWP documentation and "Sites" mode for working with connected sites through your configured AI provider. Open it from the command palette, revisit past conversations, and track usage in "Assistant Insights".
* Added: Enabled supported AI apps such as Claude and ChatGPT to connect directly to MainWP Dashboard over remote MCP. Manage app access, tool permissions, and approval settings on the "MainWP MCP" page.
* Added: Introduced a "MainWP MCP" filter in "Network Activity" that can also be saved in a segment.
* Added: Enabled bulk deletion of selected backups in "Built-In Backups".
* Added: Enabled deletion of safety backups from "Restore History" after you verify the restored site. Deleting a safety backup removes the "Roll Back" option for that restore. Requires MainWP Child 6.5.
* Added: Enabled nightly updates and changelogs for add-ons through "MainWP Early Access".
* Fixed: Corrected REST API user management so regular users can be edited or deleted while the account used to connect the site stays protected from deletion and role changes.
* Fixed: Resolved a recovery passphrase setup failure for administrators whose WordPress passwords contain an apostrophe.
* Fixed: Prevented empty backup files from being uploaded to S3-compatible storage.
* Fixed: Resolved an issue where deleting backups over SFTP left empty snapshot folders behind.
* Fixed: Corrected older saved "Operations" layouts that squeezed widgets into a narrow column.
* Updated: Improved cloud backup reliability when uploads encounter temporary errors or backup tasks run across multiple sites.
* Updated: Increased upload speeds during backup restores.
* Updated: Recorded the server response code in run history when a backup download fails.
* Updated: Simplified saving "Help" settings and clarified when a page reload is required.
* Updated: Moved "Reconnect all" next to the pagination controls in the "Connection Status" widget.
* Updated: Clarified the notice shown when an older scheduled task still uses a URL without its security key.

= 6.4.2.1 - 11-10-2026 =

* Security: Strengthened Dashboard permissions, private backup storage, and communication with connected sites.

= 6.4.2 - 11-10-2026 =

* Added: pCloud as a storage destination for Built-In Backups, with support for US and EU accounts.
* Added: System appearance mode that follows device preferences, alongside per-user Light and Dark settings.
* Added: Reconnect all accessible disconnected sites from the Connection Status widget, with per-site results.
* Added: Optional delays to spread scheduled Built-In Backups task starts over a configurable time window.
* Added: Optional Manage Sites column showing abandoned plugin and theme counts.
* Added: Support for disabling site screenshot previews across the Dashboard.
* Added: Support for custom Dashboard download URLs when wp-admin access is restricted.
* Fixed: TAR Test Restore failures involving filenames containing literal question marks and mixed filename spellings.
* Fixed: Test Restore failure details are now retained and displayed in snapshot tooltips, including after automatic status refreshes.
* Fixed: Backup upload progress and retry reporting, with more reliable background upload continuation.
* Fixed: Restore and rollback dialogs recovering incorrectly after failed or lost requests.
* Fixed: Missing premium plugin changelogs are now retrieved from the Child site while preserving existing details.
* Fixed: Kept the second-level navigation toggle visible when its menu is collapsed.
* Fixed: Site Hardening visibility for users without the required permission.
* Fixed: Selected sites are now preserved when switching selection tabs while editing Built-In Backups tasks.
* Fixed: Large Built-In Backups downloads now use smaller parts to avoid server response-size limits.
* Fixed: Corrected premium plugin and theme update counts in Manage Sites and the Client Overview Sites widget, including sorting by available updates.
* Fixed: Sites with only premium updates are now included in REST API available-update filters, with accurate totals and pagination.
* Fixed: REST API site requests now return custom field values when including or excluding specific sites.
* Fixed: Custom field requests no longer overwrite site IDs, URLs, or other built-in site details.
* Fixed: Non-MainWP Changes now sync during scheduled, REST API, and WP-CLI syncs.
* Fixed: Prevented widgets from briefly overlapping while Overview pages load.
* Fixed: Uptime Monitoring Check Now now matches keywords against page content only, preventing response headers from incorrectly marking a site as Up.
* Fixed: Newly selected sites now inherit suspension when saving a suspended client, while existing individual site settings are preserved.
* Fixed: Failed client saves now report an error without changing associated site statuses.
* Fixed: Resolved WP-CLI errors when unignoring plugin and theme updates, with support for selecting a specific version.
* Fixed: Bulk disconnection through WP-CLI now continues after individual site failures and reports the overall result.
* Fixed: Improved REST API update queue failure handling and reporting of sites that could not be queued.
* Fixed: Test Restore now correctly records unsupported backup formats.
* Fixed: Corrected backup subfolder paths containing leading or repeated separators.
* Fixed: Prevented PHP deprecation warnings when changing user passwords on servers without the mbstring extension.
* Fixed: Built-In Backups rejecting valid Windows drive-letter paths for the private backup directory.
* Fixed: Roll Back leaving files from the restore behind. Roll Back now removes leftover files within the safety backup’s captured scope when its file list can be verified.
* Fixed: Authentication for the first Application Password created in MainWP, including from the MCP page.
* Updated: Flagged sites running MainWP Child versions older than 6.4 and prevented adding them to Built-In Backups tasks.
* Updated: Backup task API results now count retrying uploads as pending and permanent upload failures as failed.
* Updated: Improved API Access labels, API key save messages, and copy-key guidance.
* Updated: Corrected Site management labels, help links, CSV guidance, and markup.
* Updated: Improved Network Activity labels, guidance, and event naming.
* Updated: Identified MainWP MCP activity in Network Activity.
* Updated: Removed stored sync-response excerpts and sanitized diagnostic output.
* Updated: Improved the Get MainWP Pro overlay layout and accessibility.
* Updated: Corrected Password Policy documentation to describe password-change reminders.
* Updated: Restricted creation, migration, and editing of legacy REST API v1-compatible keys to unrestricted administrators.
* Updated: Improved Built-In Backups error readability, added requirements guidance, and clarified folder locations in error messages.
* Updated: New remote backup folders now include site names for easier identification.
* Updated: Upgraded the Dashboard widget layout library to GridStack 14.1.0.
* Updated: Corrected WP-CLI help, available options, and command examples.
* Updated: Improved privacy checks when renaming tags through restricted API access.
* Updated: Improved handling of connection renewal and disconnection error messages.
* Updated: Clarified the database permissions required for Test Restore.

= 6.4.1 - 11-3-2026 =

* Added: Command Palette support for searching sites and clients, with shortcuts to open or sync sites.
* Added: Preview and confirmation support for plugin and theme changes through MainWP MCP.
* Added: Connected AI tools can now access configured API Backups providers and saved backup request dates.
* Added: WordPress 6.9 requirement notice when setting up MainWP MCP or MainWP Control on older installations.
* Added: Separate Team Control permissions for deleting backup snapshots and running Clean Up.
* Added: Access keys for system cron URLs, with a 60-day transition period for existing installations.
* Fixed: Improved automatic cleanup of local backup files after temporary backup and transfer activity completes.
* Fixed: Improved retention protection for delayed, retried, and resumed cloud backup uploads.
* Fixed: Prevented overlapping backup checks caused by repeated update actions.
* Fixed: Applied the Require a Backup Before an Update setting consistently across Updates, Plugins, and Themes pages.
* Fixed: Preserved date and other filename placeholders when saving backup tasks.
* Fixed: Resolved certificate errors when configuring Amazon S3 or Wasabi storage with dotted bucket names.
* Fixed: Restored the ability to change S3 storage encryption back to None.
* Fixed: Improved backup setup error messages and allowed Test Restore checks to retry after saving Backup Settings.
* Fixed: Prevented duplicate backup failure messages and improved text wrapping in progress dialogs.
* Fixed: Prevented duplicate featured image attachments when reopening posts in Legacy Edit.
* Fixed: Prevented action buttons from overflowing Manage Plugins and Manage Themes results.
* Fixed: Improved Daily Digest email formatting in plain-text and HTML modes and removed broken version links.
* Fixed: Corrected site costs, license types, renewal dates, and site and client cost shares returned to connected AI tools.
* Fixed: Restored progress tracking for background synchronization and update operations through connected tools.
* Fixed: Corrected event timestamps and time zone information in Uptime Monitoring alert emails.
* Fixed: Improved compatibility and error reporting when integrations update Dashboard settings.
* Fixed: Prevented warnings when integrations retrieve default advanced settings.
* Fixed: Corrected Keyword Monitoring checks for all request methods, including empty pages and pages containing only 0.
* Fixed: Corrected Uptime Monitoring notifications when required keywords are missing.
* Fixed: Corrected Uptime Monitoring charts to display average daily response times instead of inflated totals.
* Fixed: Improved AI page layouts, Knowledge descriptions, and related interface text.
* Fixed: Prevented missing MainWP Child version information from incorrectly blocking update previews and actions.
* Fixed: Displayed an error when site settings cannot be saved.
* Fixed: Corrected Client and Cost Tracker labels, help links, and form behavior.
* Fixed: Updated Uptime and Site Health Monitoring help links.
* Fixed: Corrected weekday, backup tolerance, and Translation Updates labels.
* Fixed: Prevented mobile Overview page visits from changing saved desktop widget layouts.
* Fixed: Ensured suspending or reactivating clients through Edit Client or connected tools also updates their associated sites.
* Fixed: Improved error reporting when extensions cannot access a site or lose its connection.
* Fixed: Improved license refresh and licensing guidance for MainWP Pro members.
* Fixed: Restored Manage Themes access and theme activation for Team Control users with the Activate Themes permission.
* Fixed: Resolved snapshot deletion and retention cleanup failures on some upgraded installations.
* Fixed: Corrected license status after rejected keys and improved license refresh error messages.
* Fixed: Network Activity events are now preserved when moving them to the archive fails.
* Fixed: Insights charts now display names containing special characters correctly, without extra quotes or encoded text.
* Fixed: Improved backup upload verification for Cloudflare R2 and other S3-compatible storage.
* Fixed: Corrected theme and tag counts in Insights charts and improved the formatting and safety of CSV downloads.
* Fixed: Dropbox and SFTP backup verification no longer treats an unavailable file size as an empty file.
* Fixed: Successful backup uploads now clear error messages from earlier failed attempts.
* Fixed: Corrected client tag names when tags are shared across sites or contain commas.
* Fixed: Backup upload failures now show clearer messages with the correct storage destination details.
* Fixed: Improved Insights chart legend colors and the display of client charts with long names.
* Fixed: Added clearer connection failure messages and guidance across site management, setup, licensing, APIs, and WP-CLI.
* Fixed: Improved the readability of Insights pie chart legends across light and dark themes.
* Fixed: Prevented errors when unignoring plugin and theme updates through the REST API.
* Fixed: Cloud restores can now use verified remote backup copies while keeping local inventory files needed for incremental backups.
* Fixed: Automatic site sync now resumes its remaining sites correctly after Trusted Updates runs.
* Fixed: REST API site requests now handle custom field names consistently regardless of capitalization.
* Fixed: Trusted Updates now resumes after timed-out runs so sites on larger networks are not repeatedly skipped.
* Fixed: Tag chips now show the correct names, links, and colors for duplicate names and names containing commas.
* Fixed: Starting updates through the REST API no longer causes automatic site sync to skip pending sites.
* Updated: Improved the Light/Dark mode switch and Dashboard menu accessibility.
* Updated: Strengthened Team Control permission checks for accessing Dashboard settings through the REST API.
* Updated: Masked passwords and other credentials in site import logs and failed-row CSV exports.
* Updated: Updated the bundled phpseclib cryptography library to version 3.0.58.
* Updated: Improved release checks for backup retention.
* Maintenance: Prepared Built-In Backups for future compatibility improvements.
* Maintenance: Improved automated backup settings and release testing.

= 6.4 - 10-29-2026 =

* Important: MainWP Dashboard now requires PHP 8.3 or newer.
* Important: Built-In Backups requires the matching MainWP Child release. File backups and restores are currently unavailable on hosting configurations where `wp-content` is outside the WordPress core folder; database-only backups and restores remain supported.
* Added: Built-In Backups (beta) - back up and restore WordPress sites directly from MainWP without an additional backup plugin. Schedule full, database-only, files-only, or incremental backups; store copies locally or offsite using S3-compatible storage, Google Cloud Storage, Dropbox, or SFTP; and restore snapshots with optional safety backups and rollback. Includes encryption, flexible retention policies, backup health monitoring, and management through the Abilities API.
* Fixed: Invalid site tag updates through the REST API could remove existing tag assignments.
* Fixed: Invalid client-note values could overwrite existing notes instead of being rejected.
* Fixed: Uptime Monitor settings now preserve disabled down confirmations and correctly clear repair attempts after a successful save.
* Fixed: Advanced Settings now displays a validation message when the Child request timeout is invalid.
* Fixed: Improved Add Site success notices and connection error messages.
* Fixed: Improved handling of quotes, commas, backslashes, and failed-row retries in Users CSV imports.
* Fixed: Connectivity charts now display accurate proportions for Connected, Disconnected, and Suspended sites.
* Fixed: Resolved PHP compatibility warnings in REST settings handling.
* Fixed: Sites filters and totals now refresh correctly when connection status changes after syncing or reconnecting.
* Fixed: Preserved existing API Backups credentials when replacements cannot be saved, in both Settings and per-site settings.
* Fixed: Prevented imported post images from overwriting existing files.
* Fixed: Corrected site counts in multi-user mode.
* Fixed: Corrected Updates pagination to prevent extra empty pages.
* Fixed: Preserved the selected SSL version when adding sites through APIs and automation tools.
* Fixed: Ensured APIs and automation tools respect the Ignore Translation Updates setting.
* Fixed: Corrected bulk site reconnection, connection check results, and progress reporting for Dashboard tools.
* Fixed: Removed an unnecessary delay after Add-on update checks.
* Fixed: Prevented repeated scheduled site syncs after moving the Dashboard timezone backward.
* Fixed: Restored bulk post and page management for Team Control staff with the required permissions.
* Fixed: Kept site deletion details visible in Logs and Insights.
* Fixed: Prevented generated credential key files from overwriting existing keys.
* Updated: Strengthened Team Control permissions and site access enforcement across Dashboard actions, widgets, APIs, background tasks, Cost Tracker, and plugin and theme management.
* Updated: Restricted legacy API-key creation and editing to unrestricted administrators.
* Updated: Strengthened permissions for legacy REST API plugin and theme deletion, site reconnection, disconnection, and user session management.
* Updated: Improved compatibility with restricted Team Control roles to prevent server errors.
* Updated: Strengthened handling, storage, and protection of HTTP authentication details, extension license keys, and other credentials, including generated key files.
* Updated: Strengthened protection of private site information in API responses, connection errors, and notification emails.
* Updated: Improved security and validation of API requests, CSV imports, plugin details, Cost Tracker icons, and activity logs.
* Updated: Imported user passwords are excluded from import logs and failed-row CSV downloads.
* Updated: Improved handling of site names, messages, custom fields, and remote requests across the Dashboard.
* Updated: Improved SSL certificate verification when adding and importing sites, connecting to Vultr, and communicating with licensing and download services.
* Updated: Strengthened Add-on response validation and download security.
* Updated: Added administrator-password support when connecting sites through WP-CLI, with verified HTTPS by default.
* Updated: Site Hardening now checks PHP versions against supported branches and security releases using cached PHP.net data.
* Updated: Server Information and Quick Setup now consistently display the PHP 8.3 requirement, replacing obsolete PHP upgrade notices.
* Updated: Simplified the Quick Setup wizard for a faster, more streamlined setup experience.
* Updated: Renamed the backup extensions navigation group to Backup Integrations.
* Updated: Clarified Knowledge help text and standardized knowledge modal title capitalization.
* Dev: Added the `mainwp_get_sql_where_allow_access_sites` hook for retrieving existing site-access query conditions.
* Dev: Added the `mainwp_developer_generate_tweaked_request_params` hook for configuring outgoing request parameter mappings, with matching MainWP Child support.

= 6.3 - 10-13-2026 =

* Security: Strengthened permission checks, site-access validation, and request handling throughout the Dashboard.
* Added: Introduced Knowledge, a central place to store your agency’s information and working instructions for clients and sites, which connected MCP and AI tools can access and manage according to each user’s permissions.
* Added: Introduced a “Connect an AI Tool” panel in the Application Password success dialog and onboarding notice, with prefilled MainWP MCP server configurations for Claude Code, Cursor, and VS Code.
* Added: Introduced an “AI” menu with a landing page for Knowledge, MainWP MCP, and MainWP Control.
* Added: Introduced guided setup pages for MainWP MCP and MainWP Control, allowing users to create an Application Password and copy the ready-to-use configuration without leaving the page.
* Added: General Settings option to check for abandoned plugins and themes using their local file date when WordPress.org has no last-updated date. ([PR906](https://github.com/mainwp/mainwp/pull/906)) - thanks [laukatudev](https://github.com/laukatudev)
* Fixed: Automatic-update emails now follow their saved notification settings.
* Fixed: Ignored updates no longer appear in Dashboard update counters.
* Fixed: Cost Tracker prices no longer lose their value after an upgrade.
* Fixed: Client Overview now works correctly for restricted Team Control users and hides management controls they cannot use.
* Fixed: Client notes now preserve supported formatting while safely handling potentially unsafe content.
* Fixed: Saving a site no longer removes its Google Analytics mapping or displays an unnecessary uptime-monitoring warning.
* Fixed: Client imports and management now validate and safely handle client details and images.
* Fixed: Site deletion now cleans related data consistently and avoids partially removing a site when deletion fails.
* Fixed: Resolved an issue where successful WordPress core auto-updates were incorrectly recorded as failed.
* Fixed: Resolved issues with automatic update notification emails by including WordPress core updates with their previous and new version numbers and preventing PHP warnings for sites with core-only updates.
* Fixed: Improved uptime monitoring accuracy when multiple heartbeat records have the same timestamp.
* Fixed: Improved reliability of website uptime notifications when monitoring data is returned in different formats.
* Fixed: Plugin and theme pages now handle missing or empty website data as an empty list and display a count of zero.
* Fixed: Plugin update checks now use the plugin’s key when update information does not provide a slug, helping ignored-update settings apply consistently across automatic, scheduled, and manual checks.
* Fixed: Ignored plugin updates are now counted consistently when filtering and displaying updates.
* Updated: Improved the redaction of sensitive data in connection failure details when raw response data is displayed.
* Updated: Restored user, event, and site filtering to the Network Activity widget, including saved filters and the User column.
* Updated: Improved site connection and synchronization with clearer setup guidance, more useful diagnostics, and configurable MainWP Child request timeouts.
* Updated: Updates started through MCP and AI tools can now be previewed and require confirmation before running. Ignored updates and site-wide update exclusions are no longer installed.
* Updated: Improved Team Control permissions throughout the Dashboard so users and API keys can access only the sites and information assigned to them.
* Updated: Upgraded the bundled PHPSecLib library to address upstream security issues and improve compatibility.
* Updated: REST and Abilities responses so restricted requests receive a not-found response for inaccessible records.
* Updated: API-key authentication to apply only to MainWP REST routes and reject keys whose owners no longer exist.
* Updated: REST v2 behavior for batch operations, session destruction, monitoring settings, and per-site update results.
* Updated: Site-deletion hooks to run only after successful deletion and removed the mainwp_ga_delete_site hook from ordinary site updates.

= 6.2.3 - 10-12-2026 =

* Security: Hardened REST API key authentication, permissions, lifecycle, and caching.

= 6.2.2 - 10-1-2026 =

* Fixed: PHP fatal error when saving Monitoring settings while uptime monitoring is enabled.

= 6.2.1 - 9-30-2026 =

* Fixed: Resolved an issue where enabling global uptime monitoring left monitors for previously added sites disabled.
* Fixed: Removing a website now also removes its associated monitors and monitoring data.
* Fixed: Improved database schema comparisons to correctly handle nullable defaults without misinterpreting markers inside quoted SQL values.
* Fixed: Database upgrades now ensure group records include the required identifier and primary key.
* Fixed: Resolved an issue affecting tag updates through REST API v2.
* Fixed: Update rows now leave the version field blank when version information is unavailable.
* Fixed: Resolved inconsistencies when processing update and synchronization responses.
* Updated: Improved upgrade status reporting for plugins, themes, and translations, including clearer handling when upgrades begin or cannot proceed.
* Updated: Strengthened authenticated and renewal request signatures with a longer, cryptographically random nonce.
* Updated: Missing primary monitors are now repaired automatically, restoring monitoring for affected sites.
* Updated: Clarified the notices on the “Edit Client” and “Edit User” screens that leaving fields blank preserves their existing values on child sites.
* Updated: Improved tag readability by validating background colors and automatically selecting contrasting black or white text.

= 6.2 - 9-9-2026 =

* Fixed: Improved database size notices on the Operations and Client Overview pages with appropriate spacing and context.
* Fixed: Sorting by URL in the Connection Status widget.
* Fixed: File input field sanitization issues specific to Windows hosts.
* Fixed: Prevented unnecessary loading overlays and processing errors when the overlay is unavailable.
* Added: New Database section to Server Information with database version, size, prefix, privilege status, and table health information.
* Added: System Monitor for WordPress cron health with scheduled checks, fallback execution, and manual triggering.
* Added: Command Palette trigger in the header for quicker navigation in supported WordPress setups.
* Added: Optional request signature verification for authenticated requests using structured signing details and request IDs.
* Added: Support for exact client field names and values, including empty values and "0", in searches and API requests.
* Added: Validation of supported groups, actions, and item formats for REST API batch requests.
* Added: Automatic cleanup of cost records when clients or tags are deleted through the REST API.
* Added: Re-introduced the User column in the Network Activity widget.
* Updated: Improved privacy-safe diagnostics for unexpected responses without recording sensitive response content or URLs.
* Updated: Improved validation and normalization of JSON input for GET and DELETE capability requests.
* Updated: Improved REST API error handling for invalid, ambiguous, oversized, malformed, or incorrectly typed request data with clear 400 responses.
* Updated: Expanded REST API batch operations, API key management, and cost tracking associations.
* Updated: Adjusted the Plugin Details modal height.
* Updated: Standardized site name URL formatting in Insights Events by removing HTTP prefixes and trailing slashes.

= 6.1.8 - 8-25-2026 =

* Fixed: Improved self-connection checks by using the standard AJAX endpoint and more reliable request and response validation.
* Added: Support for the Cloudways REST API v2 in "API Backups", with secure access-token authentication and continued support for legacy API credentials.
* Added: Option to bypass cache during Uptime Monitoring checks, with global and per-monitor settings to help improve the accuracy of site availability checks.
* Added: Localized titles for Network Activity changes involving site registration, users, comments, URLs, homepage settings, date and time, updates, language, site title, and site icon.
* Updated: Improved activity log entries for system settings and database changes with clearer, more descriptive object titles.
* Updated: default Network Activity settings to exclude additional event types from logging.

= 6.1.7 - 8-18-2026 =

* Updated: Improved the connection status table layout in the "Connection Status" widget for a cleaner, more focused presentation.
* Updated: HTTP response options are now shown only in global settings, preventing them from appearing in individual monitor configurations.

= 6.1.6 - 8-5-2026 =

* Fixed: Corrected Site Health calculations and REST API responses so health scores accurately reflect each site's status, including sites with missing, malformed, negative, or critical issue data.
* Fixed: Corrected multiple REST API v2 schemas and pagination settings for automatic updates, uptime monitoring, expected status codes, tag site counts, and client custom fields, including support for the deprecated `pre_page` alias.
* Fixed: Improved REST API validation and response handling to reject malformed settings, prevent PHP 8 errors and unintended batch operations, validate custom option names, and exclude sensitive or internal data from responses.
* Fixed: Improved REST API validation so invalid monitoring values, unsupported enum formats, and unsupported batch update requests return appropriate errors.
* Fixed: Ensured uptime monitors correctly report a DOWN status when no HTTP status code is received.
* Fixed: Resolved an issue that could leave the site removal process stuck in the "Removing" state on some hosting environments.
* Updated: Redesigned the "Connection Status" widget with tabbed filtering, live connection totals, paginated site details, in-widget reconnection, and more accurate staging site status reporting.
* Updated: Improved uptime monitoring retry scheduling so retries occur only after a valid retry time has been set and the configured retry interval has elapsed.
* Updated: Improved REST API pagination compatibility and expanded schemas for monitoring settings, update flags, expected statuses, and site counts.
* Updated: Replaced the generic __() JavaScript translation function with a namespaced MainWP translation helper to prevent conflicts with other scripts.
* Dev: Added the mainwp_add_site_top_navigation and mainwp_add_site_tabs_content hooks to support custom navigation and tab content on the "Add Site" screen.

= 6.1.5 - 7-28-2026 =

* Fixed: Corrected misspelled "Required" indicators for the "Site URL," "Admin Username," "Security ID," "Client Name," and "Client Email" fields in the setup wizard.
* Added: Added an additional connection retry when the expected site data is not returned on the first attempt, improving connection reliability.
* Updated: Improved the loading performance of the "Network Activity" widget by limiting the overview to activity recorded within the last 24 hours.
* Updated: Improved the loading performance of the "Updates Overview" widget by optimizing update queries, separating summary totals from detailed action data, and loading site and update details only when needed.

= 6.1.4 - 7-21-2026 =

* Fixed: Corrected the display of site health indicators in the sites monitoring table so they now follow the configured site health setting.
* Fixed: Corrected the text color in the "Help" popup when using the default light theme.
* Added: Added a confirmation prompt when disabling "Installed Plugins Sync" in the "Advanced" settings to help prevent accidental changes.
* Added: Added Site Lockdown Security for MainWP to the available extensions catalog.
* Updated: Improved DNS resolution for connection and uptime monitoring checks by limiting lookups to relevant A, AAAA, and CNAME records.

= 6.1.3 - 7-7-2026 =

* Fixed: Improved core auto-update retry behavior by re-queuing failed updates when the last failure is older than 6 hours.
* Updated: Improved uptime monitoring scheduling so the latest check time is saved more reliably before checks begin.
* Updated: Server information displays to keep the “Last Run” value accurate for child site uptime monitoring.
* Updated: Import clients process so it does not require associated child sites.

= 6.1.2 - 6-23-2026 =

* Security: Restricted access to MainWP `bulkpost` and `bulkpage` custom post type functionality by requiring the `manage_options` capability.
* Fixed: Improved Plesk API URL construction to properly handle slash combinations in request paths and prevent potential request errors.
* Fixed: Resolved an issue where the "Manage Sites" list did not immediately reflect changes to a site's suspension status.
* Fixed: Resolved a support modal overlay issue on the Lighthouse Integration page.
* Added: Category management for custom post types now shows site associations through contextual tooltips/popups, making it easier to see which sites contain each category.
* Updated: Updated page navigation links that open in new tabs to include proper attributes, helping protect user sessions.

= 6.1.1 - 6-2-2026 =

* Fixed: Resolved a duplicate `LIMIT` clause in the log archive batch query to prevent query errors during log processing.
* Updated: Improved directory permission handling for user and site directories to ensure more consistent access control across the Dashboard.
* Updated: Simplified REST API availability checks for v1 and v2 endpoints to streamline behavior and reduce internal validation complexity.

= 6.1 - 5-26-2026 =

* Important: Version 6.1 includes internal connection handling changes. Rolling back to a version earlier than 6.1 may temporarily disconnect child sites from your MainWP Dashboard. If this happens, reconnect the affected sites from the Manage Sites page using the Reconnect bulk action.
* Security: Strengthened protection for internal key files by replacing predictable file names with secure, non-guessable identifiers and tightening directory permissions for related storage locations.
* Security: Improved protection of stored extension license keys by encrypting them at rest and avoiding unnecessary plaintext caching.
* Security: Updated API credential fields to display masked placeholders instead of stored values, preventing sensitive keys from being exposed in page HTML.
* Security: Removed sensitive authentication fields from REST API site responses to prevent credentials from being exposed through API requests.
* Security: Improved REST API key storage by hashing new consumer secrets at rest while maintaining compatibility with existing keys.
* Security: Removed unused legacy connection and API key handling paths, with safer comparison handling for any existing legacy records.
* Fixed: Improved validation when restoring saved table layouts to ensure saved column structures match the current table, preventing broken or incorrect table displays after updates.
* Fixed: Resolved an issue with saving plugin and theme notes on Auto Update pages.
* Fixed: Resolved an issue with fetching child site favicons when connecting a site.
* Fixed: Resolved an issue where installed plugin and theme names were not displayed in the Object column in Network Activity.
* Fixed: Enhanced application stability by refining initialization conditions for admin notifications related to log database monitoring.
* Fixed: Improved group visibility filtering to ensure users without management permissions only see groups they are authorized to access.
* Fixed: Typos and inconsistencies in user login event log descriptions and action identifiers for improved clarity and consistency across Network Activity logs.
* Updated: Improved code quality and internal handling in several areas.
* Updated: Improved uptime column rendering in the sites list with intelligent caching for faster display of uptime information.
* Updated: Updated the PHPSecLib library to the latest version.
* Updated: Refreshed the light theme using the newer dark theme structure for improved consistency across the Dashboard UI.
* Updated: Tuned the light theme shell, navigation, top bar, shadows, and client icon rendering for a more polished interface.
* Updated: Improved the "Manage Updates" action for outdated themes in Site Hardening to open the relevant "Theme Updates" tab.

= 6.0.12 - 5-5-2026 =

* Fixed: Improved site management stability with enhanced handling of site data to prevent errors in edge cases.
* Fixed: An issue with logging auto-updates in the Network Activity logs.
* Updated: Improved performance when performing bulk syncing.
* Dev: Preserve response envelope for `_fields` REST API v2 requests in sites controller.

= 6.0.11 - 4-28-2026 =

* Fixed: Improved performance when performing bulk updates.
* Fixed: The "Updates Overview" widget now includes only connected child sites in its overview counts.
* Added: A duplicate cost action to create a prefilled copy of an operational cost. [(Feature request by Stéphane)](https://voice.mainwp.com/p/cost-tracker-duplication)
* Added: A WordPress tab path to access ignored core updates through the existing "View Ignored Updates" button.
* Added: Support for the `custom_fields` parameter in the `sites` REST API endpoint.
* Added: "Copy Permalink" and "Copy ID" actions to the pages and posts table dropdown menus.
* Updated: Server Information report exports now always use English to make support requests easier to review.
* Updated: Cache invalidation is now limited to fewer scenarios to reduce unnecessary cache clearing.
* Updated: Changed the default value of the `mainwp_module_log_disable_cron_log` filter to `false` so cron logging remains enabled by default.
* Updated: Kept abandoned check actions visible in empty states for easier access.
* Updated: Centralized screenshot URL generation and thumbnail metadata across pages for more consistent and maintainable preview behavior.

= 6.0.11-er.2 - 4-24-2026 =

* Fixed: Improved performance when performing bulk updates.
* Added: A WordPress tab path to access ignored core updates through the existing "View Ignored Updates" button.
* Added: Support for the `custom_fields` parameter in the `sites` REST API endpoint.
* Updated: Kept abandoned check actions visible in empty states for easier access.
* Updated: Centralized screenshot URL generation and thumbnail metadata across pages for more consistent and maintainable preview behavior.

= 6.0.11-er.1 - 4-22-2026 =

* Fixed: The "Updates Overview" widget now includes only connected child sites in its overview counts.
* Added: A duplicate cost action to create a prefilled copy of an operational cost. ([Request by Stéphane])[https://voice.mainwp.com/p/cost-tracker-duplication]
* Added: "Copy Permalink" and "Copy ID" actions to the pages and posts table dropdown menus.
* Updated: Server Information report exports now always use English to make support requests easier to review.
* Updated: Cache invalidation is now limited to fewer scenarios to reduce unnecessary cache clearing.
* Updated: Changed the default value of the `mainwp_module_log_disable_cron_log` filter to `false` so cron logging remains enabled by default.

= 6.0.10 - 4-21-2026 =

* Fixed: Resolved an issue that could reduce concurrency during plugin and theme installation and update processes.
* Fixed: Improved site selection for continued updates to reduce missed or duplicate update runs.
* Fixed: Restricted monitor widget data to authorized sites only and improved monitor status query performance.
* Updated: Improved site loading performance by optimizing site queries and refining filtering, sorting, and cache handling.

= 6.0.9 - 4-14-2026 =

* Fixed: Improved uptime monitoring status tracking and retry behavior for failed health checks to provide more reliable monitoring results.
* Fixed: String concatenation in `mainwp.js` that introduced an extra semicolon when rendering site links.
* Fixed: Resolved an issue that could reduce sync concurrency during site synchronization.
* Added: Global search for filtering all system report tables.
* Added: A detected issues summary and report tables for each system report section.
* Updated: Improved diagnostics for REST API reachability and dashboard self-connect checks, including safer handling of unexpected response body output.
* Updated: Refreshed the "Server Information" page UX with cleaner issue summary rows and more consistent section spacing.
* Updated: Expanded Network Activity tracking to monitor core, plugin, and theme updates handled by WordPress auto-updates.
* Updated: Improved performance by better isolating data so settings and options are correctly scoped per child site.
* Updated: Click handler to sidebar site items to toggle accordion when clicking outside title/content.
* Updated: Adjusted dark theme CSS so sidebar accordion title/content use transparent background.

= 6.0.8 - 4-7-2026 =

* Fixed: Corrected a typo in the "Remove Site" button ID attribute that caused the button to malfunction.
* Fixed: Improved the stability of the site synchronization process to prevent issues with the Regression Testing feature.
* Fixed: Resolved an issue where the Network Activity feature continued logging events even when the feature was disabled.
* Fixed: An issue during site registration where URLs with and without the `www` subdomain were handled inconsistently.
* Added: Added detailed sync monitoring with per-call timing and execution data to the Custom Event Monitor.
* Added: Added an option to set a custom Network Activity data retention period in child site databases.
* Added: Added size monitoring and cleanup actions for Network Activity-related database tables on child sites.
* Updated: Optimized the log archiving process with improved database operations to resolve performance issues related to the Network Activity feature.
* Updated: Redirect URL and enhanced feedback handling in the Cost Tracker module.

= 6.0.7 - 3-31-2026 =

* Fixed: Resolved an issue causing unresponsive text editor elements in the Pro Reports add-on.
* Fixed: Corrected an issue where an unwanted text string was displayed on the Media Library page.
* Updated: Reorganized system initialization to improve menu configuration timing and better align with WordPress action hooks.

= 6.0.6 - 3-24-2026 =

* Fixed: Corrected a typo in the "Add Site" step of the Quick Start Wizard.
* Fixed: Prevented a redundant confirmation modal from appearing when running updates immediately after removing a child site from the "Manage Sites" screen.
* Updated: Improved informational messaging on the Add-ons page for better clarity.
* Updated: Moved the search field in the "Install Add-ons" modal so it remains available across all tabs.
* Updated: Refined accordion element border radius styling for better visual consistency.

= 6.0.5 - 3-20-2026 =

* Security: Updated the `phpseclib` library to address a recently [disclosed vulnerability](https://nvd.nist.gov/vuln/detail/CVE-2026-32935). The issue does not affect MainWP in normal usage.

= 6.0.4 - 3-17-2026 =

* Fixed: Resolved a WordPress database error caused by a call to a legacy database table.
* Fixed: Display consistency for WordPress core updates.
* Fixed: Client assignment when updating sites via the REST API.
* Fixed: Adjusted logic for website preview image rendering to improve consistency in the interface.
* Added: Added an empty page placeholder to the "Application Passwords" page for a clearer experience when no items are available.
* Added "Execution Sync" log category with a NOTICE level (orange) and automatic start/end sync entries to surface runtime-based sync progress.
* Updated: Removed the unwanted border radius from accordion elements in "Manage Plugins" and "Manage Themes."
* Updated: Removed the "Close" button and added a close (X) icon to the "Add Application Password" modal for a cleaner interface.
* Updated: Added a page reload after successfully creating an application password so the new entry appears immediately.
* Updated: Improved update visibility handling to display appropriate empty-state messages when no updates are available for WordPress core, plugins, themes, and translations.
* Updated: Enhanced tab navigation and activation logic for the updates interface.
* Updated: Enhanced plugin update filtering logic to more reliably handle ignored updates with improved support for both legacy and new formats of ignore indicators.
* Updated: Removed the `mainwp_delete_site` action hook registration from the constructor of the MainWP database site actions class.
* Updated: Email footer link label changed from "Extensions" to "Add-ons" and the developer documentation link.

= 6.0.3 - 3-10-2026 =

* Fixed: Resolved an issue where the "Update Tag" button remained disabled when only the tag color was changed.
* Fixed: Prevented a PHP warning caused by attempts to read a non-existent property.
* Fixed: Restored the broken hamburger menu button to ensure mobile navigation works correctly.
* Fixed: Corrected child site assignment during Cost Tracker imports.
* Fixed: Improved pagination handling when cached results are used to ensure accurate offsets and result display.
* Fixed: Removed caching from auto-update detection to provide accurate real-time results.
* Updated: Improved icon alignment in the mobile menu for a cleaner layout.
* Updated: Added border radius to accordion elements and refreshed background colors for better visual consistency.
* Updated: Slightly reduced padding for second-level navigation items to improve spacing.
* Updated: Renamed the "API Access" menu item label for improved clarity.
* Updated: Enhanced extension package handling and verification during updates for improved reliability.
* Updated: Increased auto-update logging frequency from 15 minutes to 5 minutes for more timely monitoring.
* Dev: Applied minor SQL syntax formatting adjustments for improved consistency and code standardization.

= 6.0.2 - 3-3-2026 =

* Fixed: Fixed duplicate event titles appearing in the logs overview.
* Fixed: Fixed REST API site data retrieval to correctly handle ability-based lookups, ensuring site information is properly returned in API responses.
* Fixed: Fixed Abilities API pagination handling to ensure consistent integer values across client and update lists.
* Fixed: Fixed an issue where the second-level navigation could cover a dropdown menu on some pages.
* Updated: Enhanced event filtering to include related event variants for more accurate results.
* Updated: Enhanced script loading by reorganizing the initialization sequence and explicitly defining resource dependencies for improved performance.
* Updated: Added extensive translator comments throughout the application to provide better context for localization efforts, clarifying placeholder meanings and string usage patterns.
* Updated: Improved translation domain consistency by adding explicit mainwp text domain parameters to translation functions.
* Updated: Enhanced string formatting by standardizing placeholder styles for improved translation handling.
* Updated: Refined WordPress filesystem integration for improved file handling reliability.
* Updated: Updated the informational message shown when the "Network Activity" table becomes too large for better accuracy.
* Updated: Improved Abilities API input validation for batch job operations.
* Updated: Enhanced Abilities API site status checking with uptime-based monitoring support.
* Updated: Standardized site naming format across all operations in the Abilities API.
* Dev: Added the mainwp_module_logs_get_log_records hook.
* Removed: Removed bundled moment.js and clipboard.js scripts and fell back to the versions included in WordPress core.

= 6.0.1 - 2-26-2026 =

* Fixed: Database update routines now check for and remove only schema elements that actually exist (columns and indexes), preventing errors during upgrades.
* Added: Plugin search now includes a dedicated MainWP Child plugin card.
* Updated: Improved update/install error handling to avoid noisy failures and reduce risk of incomplete updates.
* Updated: Lower dimmer z-index, raise top header z-index to prevent UI elements overlapping.
* Updated: Refine modal responsive rules to fix layering and sizing for the "Install Add-ons" modal.
* Dev: A new public hook handler to "Log_Manager" that exposes log record retrieval via the `mainwp_module_logs_get_log_records` filter.

= 6.0 - 2-24-2026 =

* Fixed: Improved monitor record handling by filling missing monitor IDs from the related site ID and preventing unintended site ID updates when partial monitor data is received.
* Fixed: Navigation menu rendering to prevent ID conflicts and duplicate element references.
* Fixed: Nonce input handling in setup and posting forms for better form submission reliability.
* Fixed: An issue with setting the `active` class on the active tab menu item on the Manage Plugins and Manage Themes pages.
* Fixed: Resolved an issue where the date picker would no longer open in the Network Activity filters after a date/time value was set.
* Fixed: An issue where sorting in Sites > Updates did not persist after page reload.
* Fixed: An issue where using Page Reset on a child site's Operations page incorrectly redirected to Manage Sites.
* Fixed: Resolved an issue where post categories were not showing when creating posts in bulk.
* Fixed: A usability issue where the "Enable Site Health monitoring" tooltip could cover dropdown options in the "Quick Setup Wizard".
* Fixed: A usability issue where the confirmation modal after creating a new user did not close automatically.
* Fixed: An issue where the page could remain blank after closing the add-on promo modal because it didn't reload properly.
* Fixed: Resolved various browser console errors caused by duplicate element IDs and related issues.
* Fixed: Corrected multiple typos across the plugin UI.
* Fixed: An issue where the "Get Tags" REST API endpoint returned no results.
* Fixed: Resolved multiple PHP warnings related to undefined variables.
* Fixed: Admin link generation to ensure consistent and reliable access to WordPress admin pages.
* Fixed: An issue with displaying site selection after using the search filter.
* Fixed: Missing user information for certain objects and events in the Sites Changes feature.
* Fixed: Duplicate records appearing for certain objects and events in the Sites Changes feature.
* Fixed: Incorrect display of user information in the Sites Changes table where user IP addresses were unintentionally shown.
* Fixed: Malformed timezone information in uptime monitoring email notifications.
* Fixed: A database error that occurred when dismissing Sites Changes logs.
* Fixed: Sites Changes columns not resetting to their default state when clicking the "Reset Page" button.
* Fixed: Multiple minor cosmetic issues related to the new Dark theme to improve visual consistency.
* Fixed: Multiple PHP warnings and notices to ensure cleaner operation.
* Fixed: An issue with displaying global cPanel API settings in individual site settings.
* Fixed: An issue with saving widget size and position on widgetized pages.
* Fixed: Dashboard email alignment has been updated to center the content for improved readability.
* Fixed: Resolved an issue where the "Dismiss Changes" button remained disabled after selecting items to dismiss.
* Fixed: Prevented dismissed site changes from reappearing in the "Sites Changes" table after updating to version 5.5.
* Fixed: An issue with the accordion element icon not rotating when the element is expanded or collapsed.
* Fixed: In multiple places there was "Are you sure." so it was fixed to "Are you sure?" in confirmation popups.
* Added: Password policy management to set password-change reminders for users on child sites. [(Request by Julia)](https://voice.mainwp.com/p/force-enforce-report-2fa)
* Added: Cost import functionality for easier cost entry management.
* Added: "Jump to WP Admin" quick link in site dropdown menu.
* Added: Monitoring data retention settings with configurable duration options (30, 90, 180, 365 days, or keep forever).
* Added: Bulk delete support for client general fields to speed up cleanup and maintenance.
* Added: A confirmation step when removing installed add-ons to help prevent accidental removals.
* Added: Action buttons for quick page and post creation.
* Added: Inline license key input and validation flow on the "Add-ons" page, including a "Remember Key" option and a dedicated validation action to simplify license management.
* Added: Granular, per-action permission controls for REST API access and application passwords to improve security and administrative flexibility.
* Added: Permission-aware UI for managing application passwords, including per-row actions and dedicated edit flows based on user access rights.
* Added: Introduced new REST API endpoints for user management, including listing, creating, editing, and deleting users, CSV-based user imports, and cross-site administrator password updates with per-site result reporting.
* Added: Introduced Application Password management in the "REST API" page, allowing users to view, create, and revoke Application Passwords directly from the MainWP Dashboard (mirroring WordPress "Users" > "Edit User" for easier access).
* Added: Green coloring for the 'Enable' icon in the extensions view for better visual feedback.
* Added: Sync status tooltips that show the last synchronization time for each site.
* Added: Introduced an outdated data indicator (red badge) for sites that haven't synced in over 24 hours.
* Added: Plugin compatibility validation for PHP versions across update and activation workflows.
* Added: A quick theme switcher so users can toggle between light and dark modes from the UI.
* Added: Support for the Abilities API.
* Added: New REST API v2 endpoints for Monitoring [(Request by James)](https://voice.mainwp.com/p/add-api-endpoint-for-uptime-monitoring), Settings, and Client Fields.
* Added: A new "Plugin and Theme History" feature to provide an accessible history of actions by item and by day.
* Added: An "Import Sites" menu item on the "Add Sites" page for quicker access.
* Added: Support for the `[site.name]` token in the Site Health Monitoring notification template to allow dynamic site name insertion.
* Added: WordPress transient caching for frequently executed database queries to improve performance.
* Added: Site IP address as an available column option for the "Manage Sites" page. [(Request by Ken)](https://voice.mainwp.com/p/ip-server-added-to-sites)
* Added: Comprehensive object caching layer to enhance overall dashboard performance.
* Added: Smart prefetching for common navigation paths to reduce page load times and improve user experience.
* Added: New tracking events to the Non-MainWP Changes logging feature to provide more comprehensive monitoring capabilities.
* Added: New default "WP Version" column in the Manage Sites table.
* Added: Child site timezone information to the `$website` object.
* Added: Ability to delete plugins and themes that are currently active while respecting the recommended process of deactivating before deleting in the background. [(Request by Chrilles)](https://voice.mainwp.com/p/how-to-delete-plugins)
* Added: New default dark theme.
* Added: Loading element to widgetized pages that hides widgets before all data is loaded properly and Gridstack is loaded. [(Request by Mario)](https://voice.mainwp.com/p/display-errors-widgets-squeezed)
* Added: Descriptive labels for disabled bulk actions in the Manage Plugins and Themes pages explaining why they're disabled.
* Added: Optional auto-archiving for Sites Changes logs and the ability to delete archived logs.
* Added: Option to select which Sites Changes logs to track.
* Added: Support ticket element to the Support modal.
* Added: Color coding to the Updates columns data in the Manage Sites table. [(Request by Orchid)](https://voice.mainwp.com/p/updates-column-) and [(Nazar)](https://voice.mainwp.com/p/bring-back-color-coding-for-updates-indicators)
* Updated: Site filter PHP version options - removed "PHP Ver < 7.0" and added filters for PHP 8.1, 8.2, 8.3, and 8.4. [(Request by Philip)](https://voice.mainwp.com/p/filter-by-each-php-version)
* Updated: Reorganized site management forms with collapsible accordion sections.
* Updated: Enhanced empty-state placeholders across widgets with clearer messaging.
* Updated: Improved site connection verification flow with better guidance.
* Updated: Refined authentication setup options with clearer descriptions.
* Updated: Backup settings layout for better organization.
* Updated: Improved cost tracker terminology (Operational Costs).
* Updated: Better table layouts with improved column organization.
* Updated: Optimized cURL handle management to reduce unnecessary handle recreation and improve resource efficiency during multi-request operations.
* Updated: Redesigned the "Select Sites" header with text links and a live selection counter for clearer bulk actions.
* Updated: Improved empty-state guidance with helpful actions to make next steps more obvious.
* Updated: Refined the "Select Sites" header controls for a cleaner, more consistent workflow.
* Updated: Moved widget layout controls (save, load, delete) from the dedicated action bar into the page header to reduce UI clutter and free up space.
* Updated: Refreshed the "Create REST API Key" screen with clearer permission chips/labels, improved messaging, and better placement for the compatibility toggle.
* Updated: Applied a broader UI polish pass with more consistent spacing, cleaner page structure, and reorganized layouts across affected screens.
* Updated: Improved action buttons and bulk controls so they enable or disable correctly based on the current selection.
* Updated: Repositioned and simplified several informational notices to improve visibility and reduce clutter.
* Updated: Improved uptime monitoring retry behavior with better handling and enhanced logging of retry attempts for easier troubleshooting.
* Updated: Reorganized navigation categories with new "Content Operations" group and improved menu structure.
* Updated: Interface terminology from "Overview" to "Operations" throughout.
* Updated: Changed update count label colors to green and made badges more compact.
* Updated: Increased default page size for retrieving posts from 10 to 50 items per request.
* Updated: Consolidated website-filtering logic across REST API endpoints for more consistent behavior.
* Updated: Endpoints now return a clear error when no websites match the provided filters, preventing ambiguous responses.
* Updated: Consolidated the licensing actions bar in the "Add-ons" page header with contextual action buttons and API-key-aware prompts for clearer guidance.
* Updated: Reorganized the extensions view into segmented, accordion-style sections for "Enabled Add-ons" and "Disabled Add-ons," with aligned search behavior and slimmer action buttons for improved usability.
* Updated: Refined extension cards with clearer license and status headers, revised badges and text, improved documentation link formatting, and more intuitive remove and activate controls.
* Updated: Localized titles and implemented context-aware menu and submenu rendering to ensure correct labeling across different access levels.
* Updated: Centralized user-facing messages and field descriptions to provide consistent error text and schema help across REST API endpoints.
* Updated: Improved request validation logic to return clearer failure messages for invalid inputs, including search, count, and date-range parameters.
* Updated: Centralized message and translation handling across page operations, API responses, and error states to ensure consistent wording throughout the dashboard.
* Updated: Enhanced the REST API keys controller to support both v1 and v2 key formats, improving backward compatibility.
* Updated: Consolidated site administration link generation across dashboard pages and widgets for more consistent behavior.
* Updated: Consolidated review request notices into a single method with conditional messaging based on installed extensions, simplifying review prompt logic.
* Updated: Improved UI elements in the "Install Add-ons" modal to make add-on details easier to scan. [Request by Chrilles](https://voice.mainwp.com/p/please-make-some-proper-activatedeactivate-switches)
* Updated: Refined tooltips in the "Install Add-ons" modal to provide clearer, more helpful guidance.
* Updated: Reorganized helper messages in the "Install Add-ons" modal to better guide users through installation steps.
* Updated: Changed the privacy icon to "fingerprint" in the "Install Add-ons" modal for clearer visual meaning and consistency.
* Updated: Updated status icons in the "Install Add-ons" modal for more consistent and recognizable states.
* Updated: Clarified add-on installation instructions in the "Install Add-ons" modal to reduce confusion during setup.
* Updated: Improved button text and secondary segment styling in the "Install Add-ons" modal for better readability and dark theme consistency.
* Updated: Enhanced the reconnect actions to better handle sites with synchronization errors.
* Updated: Made the "Add" button label visible in the header controls for clearer navigation.
* Updated: Refined the site opening overlay styling and layout for a cleaner, more consistent experience.
* Updated: Updated theme installation header buttons with improved styling and larger interaction targets for better usability.
* Updated: Restricted backup link generation to authorized users only.
* Updated: Reorganized site and title column display in updates tables for improved visual consistency across views.
* Updated: Updated the theme management interface to replace deactivate buttons with lock icons for active themes.
* Updated: Updated the display of active theme status indicators across theme rows.
* Updated: Updated the API backup solution message to include direct links to the relevant settings pages.
* Updated: All help documentation links throughout the application to point to the new documentation site instead of the legacy knowledge base.
* Updated: Enhanced error reporting for upgrade operations with improved code identification.
* Updated: Improved detection and status handling for suspended sites during updates.
* Updated: Improved error handling for API response data to prevent potential crashes when unexpected data formats are received.
* Updated: Refined multiple UI labels and tooltip/button texts for clarity (e.g., "See Details" to "Details", "See Monitors" to "View Monitors").
* Updated: Improved Manage Sites table labels and core version display (e.g., "WP Version" to "Core", "Indexable" to "Index", and better core update link display).
* Updated: Adjusted table column alignment in CSS for numeric and date columns.
* Updated: Refactored updates tables for consistency by standardizing table classes/IDs and removing duplicate `<thead>` sections.
* Updated: Improved updates table column headers for clarity (e.g., "Version" to "Detected Version") and adjusted alignment.
* Updated: Standardized dark theme table border radius using the `--area-radius` variable and added specific rules for table corners.
* Updated: Removed the emails settings table footer (`<tfoot>`) and disabled DataTables search for that view.
* Updated: Aligned checkboxes in the Manage Updates table for more consistent row layout.
* Updated: Unified MainWP review notice rendering into `render_review_mainwp_notice`, varying messaging based on installed extension count for easier maintenance.
* Updated: Default MainWP Dashboard theme selection to follow the detected OS theme preference.
* Updated: Simplified the MainWP Dashboard theme selection to Light and Dark only for new users.
* Updated: Improved the password generator on the "Add New User" page for better usability.
* Updated: Reduced console logging noise to make troubleshooting easier.
* Updated: Redesigned the "Quick Setup Wizard" for a more streamlined setup experience.
* Updated: Improved empty-state placeholders across multiple screens for clearer guidance when no data is available.
* Updated: Improved the "Admin Passwords" page UX with clearer error messages, a confirmation step before execution, an improved password generator, and an informational notice.
* Updated: Improved the "Manage Tags" page flow to make tagging more intuitive (Select Sites → Create Tag → Name → Save).
* Updated: Improved the "Manage Plugins and Themes" page with clearer info labels and updated default status indicators.
* Updated: Improved the "Network Activity" page layout by decluttering the actions bar and adjusting spacing for better readability.
* Updated: Improved the "Plugins and Themes" search results screen by showing the search keyword after search and adding pagination controls to the top of results.
* Updated: Improved the "REST API" page with a new welcome message and confirmation modals when copying API keys.
* Updated: Improved the "Add-ons" page with a welcome message, clearer separation between active and inactive add-ons, and a more prominent active add-on indicator.
* Updated: Improved the "Insights" and "Cost Tracker Summary" page with an onboarding banner, clearer element hierarchy, and more helpful empty-state placeholders.
* Updated: Default widget layouts on the "Insights" and "Cost Tracker" pages.
* Updated: Changed the display logic for the "Encrypt SSL Keys" information message so it no longer appears once encryption is completed.
* Updated: Optimized DataTables initial load configuration to improve table rendering performance.
* Updated: Added missing database indexes on filterable columns to speed up queries on large datasets.
* Updated: Repositioned the loader element on the "Add-ons" page that displays during the add-on information loading and activation process.
* Updated: Refined the status icon displayed after running updates to remove the excessive "sign in" icon.
* Updated: Disabled cron event tracking as the default value for Sites Changes logging to reduce unnecessary log entries.
* Updated: Removed excessive progress bar elements from the "Site Connection" and "Site Hardening" widgets for a cleaner interface.
* Updated: Improved monitor status display consistency across multiple dashboard views.
* Updated: Added referrer information to cURL requests used for syncing websites to enhance connection reliability and debugging capabilities.
* Updated: Redesigned the "Sites Changes" table content and styling to reflect the new logging abilities and improve user experience.
* Updated: Improved various interface elements and navigation flows throughout the dashboard to enhance user experience and streamline common workflows.
* Updated: Refined styling and layout consistency across multiple screens to improve visual clarity and reduce cognitive load for users managing large numbers of sites.
* Updated: Repositioned Updates column to a new default location.
* Updated: Adjusted alignment of sort indicator icons across data tables for improved visual consistency.
* Updated: Refined sort indicator icons in the "Updates" section to maintain design consistency throughout the interface.
* Updated: Restored border radius styling to the main content area.
* Updated: Email notification links to use new "Add-ons" terminology instead of "Extensions".
* Updated: Increased checkbox border contrast for improved visibility in Dark Theme.
* Updated: Enhanced modal element border contrast for better visibility in Dark Theme.
* Updated: Increased font weight on green buttons for improved readability in Dark Theme.
* Updated: Excluded "site sync" event from tracking in Sites Changes feature by default.
* Updated: Renamed the old Dark theme to Dark 2024.
* Updated: Dimmer element background color and blur intensity.
* Updated: Loading element style changed to double.
* Updated: Recent Posts and Pages widget layout on small screens.
* Updated: Form layout and some input field styles in the Edit User modal.
* Updated: Removed redundant tooltip elements cluttering UI.
* Updated: "Delete extensions API Activation data" feature labels and button label verbiage to "Delete add-on API Activation data".
* Updated: Label style indicating the plugin status and trusted status in Manage Plugins and Themes area.
* Updated: Moved the Quick Help menu item to the bottom of the first-level navigation bar.
* Updated: Renamed the Quick Help menu to Support and updated the item style.
* Updated: Support modal functionality to allow users to enable or disable certain features from a single screen.
* Updated: API Backups settings tab menu to display it in horizontal view.
* Updated: Server Info tables to use defined column widths for a more consistent look.
* Updated: Mobile screen navigation menu style and content by removing the hamburger.js script and introducing the Fomantic UI native Flyout element.
* Updated: Data alignment in Updates columns in the Manage Sites table.
* Updated: Edit and View Email Template modal content background color.
* Updated: Optimized the Manage Plugins and Manage Themes tables for better user experience so it does not reload data after each individual action is processed.
* Updated: Optimized the Manage Plugins and Manage Themes tables for better performance so bulk actions won't run all at once, but instead in smaller batches.
* Dev: Restructured request validation into focused helper methods to improve maintainability and error handling across REST API endpoints.
* Dev: Improved internal organization of website filtering logic to enhance code clarity and long-term maintainability.
* Dev: Enhanced validation workflows and error handling processes to reduce redundancy, strengthen stability, and improve overall code quality.
* Dev: Added the `mainwp_open_site_addition_url` hook to allow customization of the target WordPress admin URL when opening a site.
* Dev: Updated ApexCharts, DataTables, File Saver, Fomantic UI, Gridstack, PHPSecLib, and Sorting packages to their latest versions to maintain security and compatibility standards.

[See Video Changelog](https://www.youtube.com/watch?v=5b50tjskwSg)

[See changelog for all versions.](https://mainwp.com/changelog.txt)
