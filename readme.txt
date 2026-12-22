=== Barrio Suite ===
Contributors: hellobarrio
Tags: seo, contact form, form builder, schema, multilingual
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Forms and site tools by Hellobarrio: a form builder with versioned fields, entries, email notifications and privacy by default.

== Description ==

Barrio Suite starts with a Forms module:

* A drag and drop builder with text, email, phone, number, date, choices, file upload, consent, hidden fields and page breaks.
* Conditional logic, checked in the browser and again on the server.
* Every saved form is a new version: each entry keeps the labels and the consent text the visitor read.
* Entries with search, filters, bulk actions, notes and CSV export.
* Email notifications with merge tags, conditions, attachments and your own SMTP server.
* Privacy by default: no IP address, user agent or referrer is stored, uploaded files go to a protected folder (archives and code files are refused), entries can be deleted automatically after a number of days, and the WordPress personal data tools find them by email address.
* A block and the `[barrio_form id="…"]` shortcode, both cache friendly (no nonce in the page).
* Translations of every text when an extension provides the languages (for example WPML).

And an SEO module: titles and meta descriptions, Open Graph, JSON-LD (organization, website, page and breadcrumbs), the WordPress sitemap with only indexable content, redirects (also created when the URL of a content changes, and imported or exported as CSV) and llms.txt, with an SEO panel in the editors and the term pages that shows the Google and social previews and a score with the checks to improve. The title of the home page stays the one of WordPress until you write your own. With another SEO plugin active (Yoast SEO, Rank Math, All in One SEO, SEOPress or The SEO Framework) it only does the redirects.

And a Performance module, with what WordPress already provides and no external services: new JPEG images in WebP or AVIF, speculative loading of the next page, and a lighter page head, without the emoji script and styles, the generator tag, the RSD link and the shortlink.

And a Blocks module, for the block editor, chosen role by role in Barrio → Settings → Roles: the blocks people can insert, and restrictions such as no heading 1, only the colors and font sizes of the theme or no code editor. Administrators always have everything, and the contents do not change. In Barrio → Features it also chooses the editor of each content type (block, classic or none) and can turn off the patterns from WordPress.org and the Openverse images.

And an Ordering module: a manual order for the content types and taxonomies you choose in Barrio → Features, dragged (with the keyboard too) from a Reorder button next to Add, with the hierarchy of pages and categories. It applies wherever the site lists those items without another order, WPGraphQL included.

And an Alt text module: the alternative text of the images, and if you want their title, written by Google AI looking at each image, with a Generate button in the image details, in bulk from Barrio → AI, or after each upload if you turn it on. It writes only where the alt text is missing. Optionally, images already in the contents without it use the one of the Media Library. Nothing is sent to Google until you click, turn the upload switch on or an AI agent asks for it.

And an Opening hours module: the week, with more hours a day and closings after midnight, and special days such as holidays, with a note in every language, written in Barrio → Opening hours or taken every night from the Google Business Profile of the business. The Opening hours block and the `[barrio_hours]` shortcode show the week, today, or whether it is open now, right even with page caching. Hours that come from Google show "Google Maps" next to them. With the SEO module they are also in the schema of the organization.

And a Company details module: the name, contacts, legal data (company name, VAT number, tax code, REA number, share capital, SDI code), registered and operating offices and profiles of the business, written once in Barrio → Company details and shown with the Company details block or the `[barrio_company]` shortcode, choosing the details and their order. With the SEO module they are also in the schema of the organization.

And a Popups module: a window in the middle of every page with a title, a formatted text, an image and a button, in every language, that opens 2 seconds after the page loads, or from a link or a button. Each popup can have a start and an end, and comes back after the days you choose once closed (the date is kept only in the visitor's browser); once a form in its text is sent, it does not open again. The most recent popup on wins. They are native dialogs, loaded only on the pages that have one.

And a Banners module: a line of text at the top of every page, with a link if you want, in every language, with a start and an end; the most recent one on shows up. The text scrolls only when it does not fit, with a button to pause it. The text stops under the mouse and on focus, and stays still for those who reduce motion.

And an Analytics module: the visits of the site from Google Analytics 4, in Barrio → Analytics and in a widget of the WordPress dashboard: the main numbers compared with the period before, the trend and the most viewed pages, channels, sources, devices and countries. It reads the GA4 property with the Google service account of Barrio → Settings: no Google sign-in, no tracking code and no copy of the data, which is kept for an hour. If you want, it replaces the WordPress dashboard with its overview.

And a Duplication module: a Duplicate link in the lists of contents and terms, in the bulk actions and in the editors. The copy is a draft of whoever duplicates it, with the content, the custom fields (ACF included) and the terms of the original, and only those who can edit the original can duplicate it. Choose the content types and the taxonomies in Barrio → Features.

And a Columns module: the columns of the lists of contents, chosen in each list with the Columns button next to Add. Move, rename and remove them, those of other plugins too, and add others, such as the ID, the featured image, the taxonomies or a custom field shown as text, number, date, image and more. Most of them sort with a click on their title and filter from the Filters button, and the filters stay in the address, so a filtered list can be bookmarked. The fields of Advanced Custom Fields are columns too, with the Barrio Suite ACF extension.

And an AI agents module: an AI client, such as Claude Code, reads and changes the site through MCP with the permissions of the user who connects with an application password, and Gemini does the same from a chat in Barrio → AI with the permissions of the user who writes. Each uses only the tool groups you turn on for it: contents and terms, media, menus, the theme (templates, styles, navigations or the additional CSS) and, for those who may edit theme files, its files with PHP, checked and tried on the site before they stay, SEO, forms (never their entries), the other modules and the site, with separate switches for reading, writing and publishing. New contents are drafts, contents go to the trash, a media file is copied to `uploads/barrio-suite/agents` before it is replaced or deleted, and settings, users and secrets stay out. The chat asks before it changes, removes or publishes something, downloads a file from an address or writes code in a text, and shows the links and the code it adds. It takes attached files into the media library, and keeps the conversations of each user, which only that user can see, for 90 days after the last message. Every call goes in a log kept for 90 days, from MCP, the chat or WhatsApp (with the Barrio Suite WhatsApp extension), where every change is undone with a click or by asking the chat: the log keeps what a change replaced, never what the AI sent. With the Barrio Suite ACF extension they also read and fill in the fields of Advanced Custom Fields, publish only with the required ones filled in, and build its content types, taxonomies and field groups. The MCP server is the Barrio Suite MCP extension, with the MCP Adapter plugin; the chat needs neither.

And a Chatbot module: a chat for the visitors, from a floating button, a block or the `[barrio_chatbot]` shortcode, that answers with Gemini only from the contents, documents and texts of the site, or says it does not know and shows your contact. It says that an AI answers, and saves the conversations only if you want, and then tells the visitors. Barrio → AI counts the requests to Google AI and limits them by month.

SEO, the lighter page head and, in the lists of the admin, Columns, Filters and Duplicate work as soon as the plugin is active. Every module can be turned off in Barrio → Settings: it disappears from the menu and from the site, and its data is kept.

In Barrio → Settings → Roles, add, rename and delete the roles of the site and choose what each one does: for each content type nothing, writing, publishing its own or everything, a few WordPress permissions and those of every module. A content type that shares the permissions of Posts can get its own, so a role can write it and not the posts.

Integrations with other plugins and services are separate extensions, so the core contains no code for third parties. Barrio → Extensions installs them with one click.

= Source code =

The admin pages are built from the sources in `assets/src` and `modules/*/assets/src` with `@wordpress/scripts` (`npm install && npm run build`). The build also contains @dnd-kit (MIT, https://github.com/clauderic/dnd-kit); icons from Lucide (ISC, https://lucide.dev/license) and Simple Icons (CC0, https://simpleicons.org). The full repository is at https://github.com/hellobarrio/suite-barrio (branch `main`).

== Installation ==

1. Upload the plugin and activate it. It needs MySQL 8.0.16+ or MariaDB 10.5+ with InnoDB: on other databases, SQLite included, the modules stay off and an admin notice explains why. The chatbot needs the PHP mbstring extension.
2. Open Barrio → Dashboard and follow the site launch steps (SMTP, email template, privacy…).
3. Create a form in Barrio → Forms and add the Barrio Form block to a page.

== Frequently Asked Questions ==

= Are my entries deleted when I delete the plugin? =

No, unless you choose so in Barrio → Settings before deleting it.

= Does it work without JavaScript? =

The form is shown, but it is sent only with JavaScript enabled: part of the spam protection runs in the browser.

= What should I know before turning on the chatbot? =

Write nothing confidential in its rules: a visitor could get it to repeat them. Behind a proxy that hides the address of the visitors, they all count as one for the limit of messages. On a site that had set it up before version 1.0.0, Linked documents and ACF fields are off until you turn them on in Knowledge.

= Does a staging copy of the site send emails? =

No. With WP_ENVIRONMENT_TYPE set to staging or development in wp-config.php, the site sends no email and the forms send nothing to Mailchimp, HubSpot or the other integrations: each entry is saved with a note for what was not sent. The barrio_outbound filter changes this.

== External services ==

Emails are sent through the SMTP server you configure in Barrio → Settings, if any.

Through MCP the AI agents module calls no AI service, except Google AI when the client asks for the alternative text of an image (the Alt text module, below): the AI client that connects to the site reads what its tools return and sends it to its provider, under the terms of that client. Its chat uses Gemini on Vertex AI, below.

When an AI agent uploads or replaces a media file, from MCP or the chat, the site downloads the file from the public address the agent gives: that server receives the request, and nothing else.

When Gemini looks for free photos in the chat, with the Web switch of the chat on (it is on until turned off in Barrio → AI), the site sends the search words it writes to Openverse (api.openverse.org), the search engine of openly licensed media of WordPress.org, and reads the photos found, with their license and attribution. Nothing else is sent, apart from the site's IP address and a user agent that names only Barrio Suite. Barrio Suite uses Openverse but is not endorsed or certified by Openverse, which does not check the licenses: check them on the page of each photo before publishing it. Openverse terms: https://docs.openverse.org/terms_of_service.html — privacy: https://wordpress.org/about/privacy/

The Google services below are contacted only after you add a Google Cloud service account in Barrio → Settings, and they use that account. Before each request the site gets an access token from Google OAuth (oauth2.googleapis.com) with the key of the service account. Nothing about the visitors of the site is sent, apart from what they write to the chatbot. Google privacy policy: https://policies.google.com/privacy

= Gemini on Vertex AI (Google Cloud) =

The AI features, from the admin, the AI agents and the chatbot (aiplatform.googleapis.com or, with a region chosen in Barrio → AI, its endpoint, e.g. europe-west8-aiplatform.googleapis.com). With the service account saved, Barrio → AI reads the regions and the models available. "Generate with AI" sends the title, the address and up to 4,000 characters of the text of a page (never the text of a password-protected post), the site name and the description of the site from the settings, or, for llms.txt, the current llms.txt of the site. The Alt text module sends an image (its large size, at most 1024 pixels, or the uploaded file when it is smaller or has no large size, up to 5 MB), its file name, the title of the content it is attached to and the description of the site from the settings: when someone clicks Generate, or after each upload if "Generate after the upload" is on in Barrio → AI, or when an AI agent asks for it, from MCP or the chat. The chat of Barrio → AI sends, at each message and after each tool it calls, the conversation so far (the messages of the user, with the pieces of the earlier conversations of the user found for each, the answers of Gemini and what the tools returned, which can be any content or setting of the groups turned on for the chat that the user can read, and the Google Analytics reports: totals and top 10 lists, no data about single visitors), the tools the user can use with their descriptions, the instructions of the AI agents, the description of the site from the settings, the date and time of the site, and the files attached in the conversation and still in the media library: the images as the Alt text module sends them, the PDFs as they are, the newest first up to 20 MB in all, the other files only by name, type and address; nothing is sent until someone writes in the chat. So that the chat can search the earlier conversations of a user, it also sends their messages and the answers, in pieces of up to 1,000 characters, to the embedding model chosen in Barrio → AI (gemini-embedding-2 unless another is chosen): each message as it arrives, all of them in the background, again when that model changes, and the words Gemini searches for; with a European or American region in Barrio → AI, to the EU or US multi-region of Vertex AI (aiplatform.eu.rep.googleapis.com, aiplatform.us.rep.googleapis.com). The site keeps the vectors that come back, numbers and not text, and deletes them with the conversation. With the Web switch of the chat on, when Gemini searches the web it sends the question it writes and the date of the site, apart from the conversation, to the same model with Grounding with Google Search: Google runs the searches and bills each one separately. Terms: https://cloud.google.com/terms

The chatbot, once its settings are saved in Barrio → AI, sends in the background to the embedding model, in pieces of up to 1,000 characters, the title and text of the published contents of the types chosen there (never password-protected) and, with the chatbot and Linked documents on, the media library documents linked in them (PDFs of up to 200 pages), when they change, and the documents and texts added to it; PDFs and images also go to Gemini, which writes their text and a short context, and so does the text of the other documents, for the context. Each question of a visitor goes to the embedding model with the one before, then, with the last 6 messages, the pieces found, the site name, the rules of the chatbot, the opening hours, the company details and the date, to the model of the chatbot; never the IP address.

= Places API (Google Maps Platform) =

The Opening hours module, only with Google as the source (places.googleapis.com). It sends the Place ID and reads the opening hours and the name of the business: every night at 3:00 (site time), when an administrator clicks Update now and when the source or the Place ID change. Terms: https://cloud.google.com/maps-platform/terms

= Google Analytics Data API and Admin API =

The Analytics module (analyticsdata.googleapis.com, analyticsadmin.googleapis.com). It sends the ID of the GA4 property you choose and the dates of the report, and reads the report; the Admin API lists the properties the service account can read. Only when someone opens Barrio → Analytics, the Barrio dashboard or the WordPress dashboard, or the AI agents read the analytics (at most once an hour for each period), and when an administrator opens its settings. Terms: https://developers.google.com/terms and https://marketingplatform.google.com/about/analytics/terms/us/

= GitHub =

This plugin installs and updates itself and its extensions from GitHub. When WordPress checks for plugin updates, when an administrator opens Barrio → Extensions or Barrio → Settings, and at night if automatic updates are on, the site downloads `catalog.json` from the latest release of https://github.com/hellobarrio/suite-barrio (at most once an hour); installing or updating downloads the zip files of that release. No data about the site or its users is sent, apart from what any HTTP request carries (the site's IP address and the WordPress user agent). GitHub terms: https://docs.github.com/site-policy/github-terms/github-terms-of-service — privacy: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement

== Changelog ==

= 1.0.0 =
* Before you update: update Barrio Suite and its extensions together. If you use the WhatsApp router, update the router first, then Barrio Suite, then the extensions.
* Before you update: the Duplicate module leaves the products of WooCommerce to its own Duplicate, unless you turn it on for them in Features. On a site that had set up the chatbot, Linked documents and ACF fields start off: turn them on in Knowledge, also on a headless site.
* Compatibility: the site no longer stops with an error when the Gutenberg plugin is active, or when another plugin or a snippet gives WordPress a value of the wrong type.
* Updates of the database: administrators no longer lose the access to some Barrio pages when two visits arrive during an update, and those who had lost it get it back; the update works also after a change of the table prefix; pages served in the meantime are not kept by page caches; archives received with the forms of the first versions are kept.
* Networks of sites: deleting a site deletes its Barrio data, if Barrio Suite is active on the main site or on the whole network, and a site without the Barrio tables no longer breaks.
* Forms: a new form notifies the site administrator by email, and a reply goes to the visitor. A wrong recipient is reported before saving, and more than one can be separated by semicolons.
* Forms: sending again after a slow answer no longer saves the entry twice; fields that accept JPG accept .jpeg too; the limit against spam no longer stops every visitor behind a private proxy; a form in a page cached for long still works; the send button waits for the script of the form.
* Forms: long CSV exports are no longer cut off, the automatic deletion goes on when a file cannot be removed and tells the administrators, a notice shows the last error of an integration, and its saved key can be removed.
* SEO: with another SEO plugin active it only does the redirects. The title of the home page stays the one of WordPress until you write your own. Private and hidden texts no longer enter the descriptions, llms.txt and llms-full.txt.
* SEO: an automatic redirect no longer hides a new content at the same address, a redirect of the home page no longer catches searches, previews and feeds, the redirect of a WooCommerce product no longer adds it to the cart twice, and a business without an address is an Organization. Faster on sites with thousands of contents.
* Opening hours: hours that come from Google show "Google Maps" next to them, and a reopening more than a week away shows its date.
* Popups: a popup no longer opens while someone writes, nor closes by itself after a form; the close button stays on the screen with a long text; a text written with the visual editor turned off is saved.
* Banners: the text scrolls only when it does not fit, and has a button to pause it.
* Alt text: a text written by hand while Google AI answers is kept. Filling the images of the contents with the text of the Media Library is now a choice, off on new sites.
* Chatbot: Linked documents reads the documents of the media library linked in the contents. A content or a document that fails no longer stops the others, the limits hold with many questions at once, and the note says when the conversation is saved.
* AI agents: Confirm shows the addresses of the links and the code a change adds, and is asked also for files from an address and for code in drafts. An interrupted step goes on without repeating what it did.
* AI agents: Undo puts back comments, menu levels and the terms of the media, and says when WordPress removed some code. Logs and conversations are deleted after 90 days also with the module off. Replacing a document gives no PHP warnings.
* Admin: what you write while a page is saving is no longer lost, and two people can save the same settings. Better with the keyboard, screen readers, high contrast and right-to-left languages; clearer messages, also when the session has expired. The Dashboard no longer has a color for each module.
* Columns, Ordering, Duplicate, Blocks and Analytics: lighter lists on sites with many tags, up to 2,000 items to reorder, a notice when a copy loses some HTML, and each part of the report on its own when one fails.
* Updates: "View details" shows what changes in the new version, and Dashboard → Updates says whether it was tested with your WordPress. In a network, automatic updates say when they cannot run because Barrio Suite is not active on the main site.
* AI agents, Theme code: a full disk no longer cuts a file, the check of the site also opens the Dashboard and refuses a change that leaves the home page empty, a headless site can change PHP files, and a file that is not in UTF-8 is not changed.

= 0.1.7 =
* Chatbot: a new module that answers the visitors from the contents of the site, the documents (PDF, DOCX, TXT, MD and images) and the texts you give it, through Google AI; when it does not know, it says so and gives the contact. On the site it is a floating button, a block or the [barrio_chatbot] shortcode. Knowledge lists the sources, Conversations the questions without an answer, and Try shows the pieces given to the AI. It does nothing until you set it up.
* Chatbot: who has only its permission manages the knowledge, the conversations and the texts; the model, the rules, the limits and saving the conversations are for administrators.
* AI: a new Barrio → AI page gathers Chat, Chatbot, Agents, Alt text and their settings, in place of the AI agents, Chatbot and Alt text pages. Model, region, instructions and embedding model move there from the Google card of Barrio → Settings, where the service account stays.
* AI: the Overview shows the requests and the tokens of each feature over time. A limit of the month for all the features, and one for each, stop the requests; what starts by itself is only counted. A notice says which features a limit has stopped.
* AI agents: a new group of tools, Chatbot, off until you turn it on: the questions the chatbot could not answer, and its documents and texts, to add or change a text.
* Blocks: Page Break is among the blocks a role can turn off.
* Fixes: the text of a content is read for the chatbot as a visitor would see it; a content that fails no longer stops the others from being indexed; a role with Generate alt text but without Upload files no longer opens an empty page.

= 0.1.6 =
* Roles: a new tab in Barrio → Settings adds, renames and deletes the roles of the site and chooses what each one does: a level for each content type, a few WordPress permissions and those of every module. A content type that shares the permissions of Posts can get its own, so a role can write it and not the posts.
* Roles: the permissions of the modules and the blocks of each role are chosen in that tab, so the modules no longer have a Permissions card; Popups, Banners and Company details no longer have a Settings tab.
* AI agents: two new groups of tools, off until you turn them on. Appearance reads and changes the templates, template parts, styles and navigations of a block theme, or the additional CSS of a classic one; Theme code reads and changes the files of the theme, PHP included, and puts a file back if the site stops. The Tools card says what each switch allows.
* SEO: the redirects are exported and imported as CSV, with a preview of what the file adds and replaces.
* SEO: the address in the JSON-LD comes from Company details, llms.txt leaves out the menu items that are private, password-protected or not indexed, and the archives of the post formats are not indexed.
* Forms: an entry records the version of the form the visitor read, also from a cached page; a version replaced more than a week before asks to reload the page instead of saving. Forms with more than one step say "Step 2 of 3".
* Test copies: with WP_ENVIRONMENT_TYPE set to staging or development the site sends no email and the forms call no integration; each entry is saved with a note for what was not sent.
* Launch guide: it says which steps were skipped, with a link to each.
* Analytics: in the trend the views have an area below and the users a dashed line, so the two differ without the color.
* Admin: breadcrumbs down to the item that is open, also in the title of the browser tab; in the tables the most frequent action of a row sits before the "⋯" menu; Move up and Move down buttons next to every drag handle; Features lists only the content types of the admin menu.
* Privacy: suggested texts for the privacy policy of the site, for Forms and AI agents, and the conversations of the chat in Export and Erase personal data.
* Banners: the text keeps its color under the mouse.
* Fixes: a database error in redirects, popups or banners no longer stops the pages; a popup that expired no longer opens from a link.

= 0.1.5 =
* Database: a module that is turned off still updates its tables, so they no longer stop a move of the site from MySQL to MariaDB.
* Database: a table that the import of a site did not create is created again, empty, instead of stopping the update of the tables.

= 0.1.4 =
* AI agents, the chat: choices as buttons and images in the answers, a search on the web and for free photos on Openverse with the Web switch, a memory of the past conversations, a confirmation that says in words what changes with a checkbox for each change, a yes written in the field that confirms like the button, Undo from the chat, and images pasted in the message.
* AI agents, MCP: every user connects with an application password and the permissions of their role, the server lists only the tools that user can use, and the command for Claude Code names the server after the site.
* AI agents: the chat from WhatsApp, with the Barrio Suite WhatsApp extension.
* Forms: `window.barrioForms.init( form )` turns on a form that enters the page after it loaded, as with page transitions.
* Columns: protected custom fields are not offered, saved or shown.
* Database: the constraints of the tables no longer stop a move of the site from MySQL to MariaDB.
* Dashboard: the cards show up to four numbers.

= 0.1.3 =
* AI agents: a new module for AI clients through MCP, such as Claude Code, and a chat with Gemini, which takes attached files, with tools turned on group by group and a log with undo; the MCP server is the Barrio Suite MCP extension, and with the Barrio Suite ACF extension they read and fill in the fields of Advanced Custom Fields and build its content types, taxonomies and field groups.

= 0.1.2 =
* Columns: a new module for the columns of the lists of contents, with sorting and filters; with the Barrio Suite ACF extension, the fields of Advanced Custom Fields too.
* Analytics: the widget of the WordPress dashboard with the numbers in cards, compared with the 28 days before; the dashboard replacement is a page of its own.
* Forms: file fields no longer accept archives and code files, and uploaded files move to `uploads/barrio-suite/forms`.
* Performance: its own Permissions, like the other modules.
* On a database without the requirements, SQLite included, the plugin activates and keeps its modules off, with a notice.
* The notices of the plugin show only on the Dashboard, on Plugins and on the Barrio pages.
* The logo of Barrio Suite in Dashboard → Updates.

= 0.1.1 =
* Analytics: sources, new and returning visitors, a curved trend line, and a new try when Google Analytics is busy.
* Popups and banners: the Visibility card, with the period as a separate switch.
* Banners: the scrolling text has no pause button anymore.
* Company details: four shortcodes ready to copy.
* Contents is now Features, and the lists of switches have All and None.
* An icon for each extension and each integration of the forms.

= 0.1.0 =
* First release.
