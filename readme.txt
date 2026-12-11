=== Barrio Suite ===
Contributors: hellobarrio
Tags: seo, contact form, form builder, schema, multilingual
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 0.1.3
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

And an SEO module: titles and meta descriptions, Open Graph, JSON-LD (organization, website, page and breadcrumbs), the WordPress sitemap with only indexable content, redirects (also created automatically when the URL of a content changes) and llms.txt. An SEO panel in the block editor, the classic editor and the term pages shows the Google and social previews and a score with the checks to improve. If the site already uses another SEO plugin, such as Yoast SEO or Rank Math, turn the SEO module off.

And a Performance module, with what WordPress already provides and no external services: the sizes of new JPEG images in WebP or AVIF (the uploaded file is kept as it is), speculative loading of the next page (prefetch or prerender, with the eagerness you choose) and a lighter page head, without the emoji script and styles, the generator tag, the RSD link and the shortlink.

And a Blocks module, for what the people who write find in the block editor, chosen role by role in Barrio → Features: the blocks they can insert, and restrictions such as no heading 1, only the colors and font sizes of the theme, no code editor, no locking of blocks, and no Author, Revisions and Parent panels. Administrators always have everything, and the contents and the site do not change. It also chooses the editor of each content type (block, classic or none, keeping the content in the REST API) and can turn off the patterns from WordPress.org and the Openverse images. Nothing changes until you choose.

And an Ordering module: a manual order for the content types and taxonomies you choose, chosen in Barrio → Features. Each of them gets a Reorder button next to Add in its list, such as Pages, to drag the items (with the keyboard too) with the hierarchy of pages and categories. The order applies wherever the site lists those items without choosing another order: archives, admin lists, the REST API, the Query Loop block and WPGraphQL. Saving it does not change the modification date of the contents, and turning it off deletes nothing. Its Permissions choose which roles can reorder.

And an Alt text module: the alternative text of the images, and if you want their title, written by Google AI looking at each image. A Generate button in the image details, a page in Barrio → Alt text with the images without alt text, to generate one at a time or in bulk, and, if you turn it on, generation after each upload, in the background. It writes only where the alt text is missing, in the Media Library, and the site uses it also for the images already placed in a content without alt text, and only those who can edit an image can generate it; its Permissions choose which roles can generate. Nothing is sent to Google until you click, turn the upload switch on or an AI agent asks for it.

And an Opening hours module: the week, with more hours a day and closings after midnight, and special days such as holidays, with a note in every language. Write them in Barrio → Opening hours, or take them every night from the Google Business Profile of the business. Show them with the Opening hours block or the `[barrio_hours]` shortcode: the week, today, or whether it is open now, which the browser recalculates so that it stays right with page caching. With the SEO module they are also in the schema of the organization. Its Permissions choose which roles can edit them; only administrators choose the source.

And a Company details module: the name, contacts, legal data (company name, VAT number, tax code, REA number, share capital, SDI code), registered office, operating offices with their phones and emails, and profiles of the business, written once in Barrio → Company details. Show them with the Company details block or the `[barrio_company]` shortcode, choosing the details and their order, on one line or as a list, such as the legal line of the footer. With the SEO module they are also in the schema of the organization. Only administrators can edit them, unless its Permissions give them to other roles.

And a Popups module: a window in the middle of every page, over a dark background, with a title, a formatted text, an image and a button, in every language. It opens 2 seconds after the page loads, and from a link or a button. Each popup can have a start and an end, and comes back after the days you choose once closed: the date is kept only in the visitor's browser. Put a form in the text with its shortcode: once sent, the popup closes and does not come back. When more popups are on, the most recent one opens, so a promotion wins over the popup of always while it lasts. They are native dialogs: Esc closes them and the focus goes back where it was. The site reads them without database queries and loads their style and script only on the pages that have one. Its Permissions choose which roles can manage them.

And a Banners module: a line of scrolling text at the top of every page, with a link if you want, in every language. Each banner can have a start and an end; when more are on, the most recent one shows up, so a promotion wins over the banner of always while it lasts. The text slows down and stops under the mouse, on focus and while touched, stays still for those who chose to reduce motion, and screen readers read it once. The site reads the banners without database queries and loads their style and script only when there is one. Its Permissions choose which roles can manage them.

And an Analytics module: the visits of the site from Google Analytics 4, in Barrio → Analytics and in a widget of the WordPress dashboard. Users, views, sessions, average duration and bounce rate compared with the period before, the trend by day, week or month, and the most viewed pages, channels, sources, new and returning visitors, devices and countries, for the last 7, 28 or 90 days, 12 months or the dates you choose. It reads the GA4 property with the Google service account of Barrio → Settings, a Viewer of the property: no Google sign-in and no tracking code, and no copy of the data, which is kept for an hour. If you want, it replaces the WordPress dashboard with its overview for the roles that can see it. Its Permissions choose which roles can see it.

And a Duplication module: a Duplicate link in the lists of contents and terms, in the bulk actions and in the block and classic editors. The copy is a draft of whoever duplicates it, with the content, the custom fields (ACF included) and the terms of the original, and only those who can edit the original can duplicate it. Choose the content types, the taxonomies and the roles that can duplicate in Barrio → Features.

And a Columns module: the columns of the lists of contents, chosen in each list with the Columns button next to Add. Move, rename and remove them, those of WordPress and of other plugins too, and add others, such as the ID, the slug, the featured image, the last modification, the template and the taxonomies without a column, or a custom field of your choice shown as text, number, date, link, image and more. Most of them sort with a click on their title, with the rows without a value at the end, and filter from the Filters button next to those of WordPress: a text, a range of numbers or dates, yes or no, a choice, with or without a value, an author or a term. The filters stay in the address, so a filtered list can be bookmarked or sent. The columns are the same for everyone who opens the list, each person can still hide some from Screen Options, and a list never saved has the columns of WordPress. Its Permissions choose which roles can change them. The fields of Advanced Custom Fields are columns too, with the Barrio Suite ACF extension.

And an AI agents module: an AI client, such as Claude Code, reads and changes the site through MCP with the permissions of the user who connects, with an application password, and Gemini does the same from a chat in Barrio → AI agents with the permissions of the user who writes. Each uses only the tools you turn on for it, group by group: contents and their categories, tags and other terms, media (with the Alt text module also the images without alternative text, and the one Google AI suggests for each), menus, SEO, forms (never their entries), popups, banners, opening hours, company details, the Google Analytics reports and the site. Reading, writing and publishing have their own switches: new contents are drafts, contents go to the trash and keep their revisions, media files are replaced or deleted after a copy, in `uploads/barrio-suite/agents`, that is deleted with its log row or once undone, and settings, users and secrets stay out. In the chat you can attach files, dragged on the message or with a button, if you can upload files and Media can write for the chat: they go to the media library, where like every file they have a public address, and each upload has its Undo. The chat asks before it changes or removes something or puts it online (a short yes written instead, such as "ok", confirms like the button, and any other message cancels it), and keeps on the site the conversations of each user, with what its tools returned, which only that user can see, reopen and delete (those written from WhatsApp stay on WhatsApp): they are deleted 90 days after the last message, and with the user. With each message of the user, the chat searches the other conversations of that user by meaning and gives the AI the closest pieces, and the AI searches them again when the user refers to something said before: next to each conversation the site keeps a vector of each piece of its messages, without copying their text, deleted with the conversation. Every call goes in a log kept for 90 days, with where it came from (MCP, the chat, or WhatsApp with the Barrio Suite WhatsApp extension, which has the switches of the chat), where every change is undone with a click, as it is next to each tool in the chat, or by asking the chat, which lists your changes made anywhere and undoes them after you confirm: what the AI created is removed, and what it changed, turned off or deleted goes back as it was, a media file with the same id. To undo, the log keeps what a change replaced (the fields it wrote, as they were, or the records it deleted), never what the AI sent. The page shows the command for Claude Code, and warns when the site has no https or the hosting removes the Authorization header. Its Permissions choose which roles can manage it and use the chat. With the Barrio Suite ACF extension they also read and fill in the fields of Advanced Custom Fields, asking for the required ones before creating a draft, and publish only with the required fields filled in, as the editor of ACF does; and, with a group of their own, create and change the content types, taxonomies and field groups of ACF. The MCP server is the Barrio Suite MCP extension, with the MCP Adapter plugin; the chat needs neither.

Every module can be turned off in Barrio → Settings: it disappears from the menu and from the site, and its data is kept.

Integrations with other plugins and services are separate extensions, so the core contains no code for third parties. Barrio → Extensions installs them with one click.

= Source code =

The admin pages are built from the sources in `assets/src` and `modules/*/assets/src` with `@wordpress/scripts` (`npm install && npm run build`). The full repository is at https://github.com/hellobarrio/suite-barrio (branch `stable`).

== Installation ==

1. Upload the plugin and activate it. It needs MySQL 8.0.16+ or MariaDB 10.5+ with InnoDB: on other databases, SQLite included, the modules stay off and an admin notice explains why.
2. Open Barrio → Dashboard and follow the site launch steps (SMTP, email template, privacy…).
3. Create a form in Barrio → Forms and add the Barrio Form block to a page.

== Frequently Asked Questions ==

= Are my entries deleted when I delete the plugin? =

No, unless you choose so in Barrio → Settings before deleting it.

= Does it work without JavaScript? =

The form is shown, but it is sent only with JavaScript enabled: part of the spam protection runs in the browser.

== External services ==

Emails are sent through the SMTP server you configure in Barrio → Settings, if any.

Through MCP the AI agents module calls no AI service, except Google AI when the client asks for the alternative text of an image (the Alt text module, below): the AI client that connects to the site reads what its tools return and sends it to its provider, under the terms of that client. What it can read depends on the groups turned on for MCP in Barrio → AI agents and on the permissions of the user it connects with. Its chat uses Gemini on Vertex AI, below.

When an AI agent uploads or replaces a media file, from MCP or the chat, the site downloads the file from the public address the agent gives, as WordPress does when it imports a file from a link: the server at that address receives the request of the site, and nothing else.

When Gemini looks for free photos in the chat, with the Web switch of the chat on (it is on until turned off in Barrio → AI agents), the site sends the search words it writes to Openverse (api.openverse.org), the search engine of openly licensed media of WordPress.org, and reads the photos found, with their license and attribution. Nothing else about the site or its users is sent, apart from what any HTTP request carries (the site's IP address), with a user agent that names only Barrio Suite. Barrio Suite uses Openverse but is not endorsed or certified by Openverse, which does not check the licenses: check them on the page of each photo before publishing it. Openverse terms: https://docs.openverse.org/terms_of_service.html — privacy: https://wordpress.org/about/privacy/

The Google services below are contacted only after you add a Google Cloud service account in Barrio → Settings, and they use that account. Before each request the site gets an access token from Google OAuth (oauth2.googleapis.com) with the key of the service account. Nothing about the visitors of the site is sent. Google privacy policy: https://policies.google.com/privacy

= Gemini on Vertex AI (Google Cloud) =

The AI features, only from the admin and the AI agents (aiplatform.googleapis.com). With the service account saved, Barrio → Settings reads the regions and the models available. "Generate with AI" sends the title, the address and up to 4,000 characters of the text of a page (never the text of a password-protected post), the site name and the description of the site from the settings, or, for llms.txt, the current llms.txt of the site. The Alt text module sends an image (its large size, at most 1024 pixels, or the uploaded file when it is smaller or has no large size, up to 5 MB), its file name, the title of the content it is attached to and the description of the site from the settings: when someone clicks Generate, or after each upload if "Generate after the upload" is on in Barrio → Alt text → Settings, or when an AI agent asks for it, from MCP or the chat. The chat of Barrio → AI agents sends, at each message and after each tool it calls, the conversation so far (the messages of the user, with the pieces of the earlier conversations of the user found for each, the answers of Gemini and what the tools returned, which can be any content or setting of the groups turned on for the chat that the user can read, and the Google Analytics reports: totals and top 10 lists, no data about single visitors), the tools the user can use with their descriptions, the instructions of the AI agents, the description of the site from the settings, the date and time of the site, and the files attached in the conversation and still in the media library: the images as the Alt text module sends them, the PDFs as they are, the newest first up to 20 MB in all, the other files only by name, type and address; nothing is sent until someone writes in the chat. So that the chat can search the earlier conversations of a user, it also sends the text of each message of the user and of Gemini with at least three words, in pieces of up to 1,000 characters, to the embedding model chosen in Barrio → Settings (gemini-embedding-2 unless another is chosen), in the background shortly after each message and again for all the saved messages when that model changes; the text of each message the user writes, with one request as it arrives, when it has at least three words and does not answer a choice or a confirmation; and, when Gemini searches, the words it searches for; with a European or American region in Barrio → Settings, to the EU or US multi-region of Vertex AI (aiplatform.eu.rep.googleapis.com, aiplatform.us.rep.googleapis.com). The site keeps the vectors that come back, numbers computed from the text but not the text, next to each conversation: they are deleted with it, 90 days after its last message or with the user. With the Web switch of the chat on, when Gemini searches the web it sends the question it writes and the date of the site, apart from the conversation, to the same model with Grounding with Google Search: Google runs the searches and bills each one separately. Terms: https://cloud.google.com/terms

= Places API (Google Maps Platform) =

The Opening hours module, only with Google as the source (places.googleapis.com). It sends the Place ID and reads the opening hours and the name of the business: every night at 3:00 (site time), when an administrator clicks Update now and when the source or the Place ID change. Terms: https://cloud.google.com/maps-platform/terms

= Google Analytics Data API and Admin API =

The Analytics module (analyticsdata.googleapis.com, analyticsadmin.googleapis.com). It sends the ID of the GA4 property you choose and the dates of the report, and reads the report; the Admin API lists the properties the service account can read. Only when someone opens Barrio → Analytics, the Barrio dashboard or the WordPress dashboard, or the AI agents read the analytics (at most once an hour for each period), and when an administrator opens its settings. Terms: https://developers.google.com/terms and https://marketingplatform.google.com/about/analytics/terms/us/

= GitHub =

This plugin installs and updates itself and its extensions from GitHub. When WordPress checks for plugin updates, when an administrator opens Barrio → Extensions or Barrio → Settings, and at night if automatic updates are on, the site downloads `catalog.json` from the latest release of https://github.com/hellobarrio/suite-barrio (at most once an hour); installing or updating downloads the zip files of that release. No data about the site or its users is sent, apart from what any HTTP request carries (the site's IP address and the WordPress user agent). GitHub terms: https://docs.github.com/site-policy/github-terms/github-terms-of-service — privacy: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement

== Changelog ==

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
