=== Darkaa QR Tickets Check-In ===
Contributors: kedji
Tags: qr code, tickets, check-in, contact form 7, event tickets
Requires at least: 5.5
Tested up to: 7.2
Stable tag: 1.0.5
Requires PHP: 7.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

QR tickets and check-in for CF7, WPForms, Fluent Forms, and more. Each form becomes a Trak event with PDF tickets and check-in links.

== Description ==

Darkaa QR Tickets Check-In connects WordPress contact forms to Trak QR tickets and check-in. Supported form plugins include Contact Form 7, WPForms, Fluent Forms, Forminator, Formidable Forms, and Ninja Forms. Each enabled form gets its own Trak event with ticket design links, check-in links, attendee reports, and QR-coded PDF tickets.

When someone submits an enabled contact form and any configured ticket condition matches, the plugin sends the selected form fields to Trak and creates a QR ticket. The plugin can also attach the generated ticket PDF to the normal transactional or notification email of the form plugin.

Main features:

* Create a Trak QR ticket project from any popular WordPress contact form.
* Keep Trak ticket fields in sync when form fields change.
* Create a QR ticket for each form submission.
* Create tickets only when a form field has a specific value (for example a payment status).
* Attach ticket PDFs to outgoing notification or transactional emails.
* Open check-in, ticket report, ticket design, and billing links from the form settings page.

This plugin requires a Trak Events API key. You can request one by email from the plugin setup page. Trak is a hosted QR ticket and check-in service from Darkaa.

= External service =

This plugin connects to Trak at `https://backend.trak.codes`.

The plugin sends data to Trak in these cases:

* When an administrator requests an API key: the entered email address, site name, and site URL are sent to Trak so Trak can email the key.
* When an administrator saves the QR tracking setup: the Trak Events API key is sent to Trak to verify it and authenticate requests.
* When an administrator enables or updates QR tracking on a form: the site URL, WordPress administrator email, creator IP address, form plugin identifier, form title, field names, field types, email field name, and ticket title template are sent to Trak to create or update the ticket project. Trak uses the creator IP address to derive a country for project metadata.
* When a visitor submits an enabled form: the submitted values for the configured form fields are sent to Trak to create the ticket.
* When PDF attachment is enabled: the plugin downloads the generated ticket PDF from Trak and attaches it to the form plugin's email.

Trak returns project links, check-in links, ticket report links, ticket design links, and ticket PDF links.

Trak service terms: https://darkaa.com/terms.html
Trak privacy policy: https://darkaa.com/privacy.html

This plugin also sends error reports to our self-hosted Bugsink at `https://bugsink.darkaa.com` so we can fix bugs. Only administrator-page JavaScript errors and server-side PHP errors are reported (error message, stack trace, plugin version, admin page URL). No visitor data and no form submission values are included. Reporting can be disabled with the `wpqrt_bugsink_enabled` filter.

== Installation ==

1. Install and activate a supported contact form plugin (e.g. Contact Form 7, WPForms, Fluent Forms, Forminator, Formidable Forms, or Ninja Forms).
2. Install and activate Darkaa QR Tickets Check-In.
3. Go to QR Tickets setup page in your WordPress sidebar.
4. Request a Trak Events API key by email, then paste the emailed key and save.
5. Choose any form from the Form List, click Configure, and enable electronic ticketing.
6. Use the generated Trak links to check in guests, view tickets, edit ticket design, or manage billing.

== Frequently Asked Questions ==

= Do I need a Trak account? =

Yes. You need a Trak Events API key before the plugin can create ticket projects. The setup page can email one to you.

= Does the plugin create a Trak project for every form? =

Only for forms where you enable QR tracking. Each enabled form gets its own Trak project.

= What happens when I change form fields? =

When you save the form configuration, the plugin updates the existing Trak project with the current form field list. Future tickets use the updated fields.

= Can the ticket PDF be emailed to the person who submitted the form? =

Yes. Enable the PDF attachment option in the form setup tab. The ticket PDF will be appended to the form notification/transactional emails automatically.

= What data leaves my WordPress site? =

The plugin sends form setup data and enabled form submission values to Trak so Trak can create QR tickets and check-in records. See the External service section for details.

== Privacy ==

This plugin sends data to Trak, a hosted QR ticket and check-in service. Site owners should disclose this in their privacy policy.

Suggested privacy policy text:

When you submit a form that issues a QR ticket, we send the information needed to create your ticket to Trak, our QR ticket and check-in service. This may include your name, email address, and other form fields shown on the form. When an administrator configures ticketing, we also send the administrator's IP address so Trak can derive country metadata. Trak uses this information to create your ticket, generate the QR code, provide check-in tools, and produce ticket reports for the event organizer.

== Screenshots ==

1. QR Tickets Setup page where administrators request or add the Trak Events API key.
2. Form List showing supported forms that can be configured for QR ticketing.
3. Connected Trak project links for check-in, tickets, design, and billing.

== Upgrade Notice ==

= 1.0.5 =
Adds live API key verification, a Recent Ticket Activity log, one-click Send Test Ticket and Start Fresh tools, smart email-field detection, and fixes PDF attachment timing across Formidable, Ninja Forms, and Forminator. No setup changes needed.

= 1.0.4 =
Adds an optional ticket condition (for example only after payment) and fixes WPForms PDF attachments. No setup changes needed.

= 1.0.3 =
Declares compatibility with WordPress 7.2 and PHP 8.6. No setup changes needed.

= 1.0.2 =
Admin error reports now go to our self-hosted Bugsink (opt out with the wpqrt_bugsink_enabled filter). No setup changes needed.

= 1.0.1 =
Metadata now identifies the WordPress form integration and stores a stable Trak source identifier.

= 1.0.0 =
Initial release with support for CF7, WPForms, Fluent Forms, Forminator, Formidable Forms, and Ninja Forms.

== Changelog ==

= 1.0.5 =
* Verify your Trak API key on save before overwriting a working key, and collapse the API setup card once connected.
* Add Recent Ticket Activity on each form showing whether tickets were created, PDFs were downloaded, and form emails received the attachment.
* Add Send Test Ticket to My Email, Disconnect & Start Fresh (creates a clean new Trak event), and Copy Support Details tools.
* Auto-detect the attendee email field on new forms, enable ticket PDF attachment by default on new forms, add a live Ticket Caption preview, and simplify settings copy and translations.
* Fix PDF attachment timing and delivery across Formidable Forms, Ninja Forms, and Forminator; skip aborted Contact Form 7 submissions; filter internal, password, and captcha fields in Fluent Forms.
* Strictly scope Bugsink error reports to this plugin's own code and strip request bodies and sensitive paths/URLs.

= 1.0.4 =
* Add an optional "Only Create Ticket When" condition: a form can issue a ticket only when one of its fields has an exact value, for example a payment status.
* Show the last registration that was skipped by the ticket condition, with the value received and the value expected.
* Fix WPForms ticketing running after the notification email, which could prevent the ticket PDF from being attached.
* Normalize field values before matching, so multi-value and long values can match.

= 1.0.3 =
* Confirm compatibility with WordPress 7.2 and PHP 8.6.
* Update the bundled error-reporting dependencies to avoid PHP 8.6 deprecations.

= 1.0.2 =
* Send admin JavaScript errors and server-side PHP errors to self-hosted Bugsink for faster bug fixes (disable with the wpqrt_bugsink_enabled filter).
* Point service terms and privacy links at the canonical Darkaa pages.

= 1.0.1 =
* Store stable event source and supported WordPress form plugin metadata.
* Derive creator location from the creator IP.

= 1.0.0 =
* Initial release with support for CF7, WPForms, Fluent Forms, Forminator, Formidable Forms, and Ninja Forms.
