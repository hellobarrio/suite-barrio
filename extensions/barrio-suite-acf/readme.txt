=== Barrio Suite ACF ===
Contributors: hellobarrio
Tags: acf, custom fields, columns, filters, ai
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

ACF fields in the Barrio Suite admin columns, to sort and filter, in its AI agents, to read and fill in, and in its chatbot.

== Description ==

Adds the fields of Advanced Custom Fields to the columns of the Barrio Suite Columns module. The Columns button of a list of contents offers the fields of the groups shown on that content type, under "ACF —" and the name of the group: a group shown only with a page template, a category or a parent counts for the whole list.

Each field is shown as its type: text, numbers and dates in the site format, yes or no, the labels of the choices, links, colors, image thumbnails, files, the titles of related contents, terms, users, the number of rows of a repeater, the address of a map. Text, numbers, dates, yes or no and single choices sort with a click on their title, and most fields filter from the Filters button: a text, a range of numbers or dates, yes or no, a choice, a term of the taxonomy of the field, with or without a value. Password fields and layout fields (tab, message, accordion, group, clone) are not offered.

It also gives the fields to the Barrio Suite AI agents, through MCP and in the chat, with the tools of the Contents group. Get the fields of a type tells them the fields of a content type, of a content (by its rules, such as a template or a category) or of an ACF block: label, type, whether required, instructions, choices and the format of the value. Create a content and Update a content then write the values, with the permissions of the user and the checks of ACF for the REST API (a choice that is not there, an image that is not an image), and every change is undone from the log of the agents. Before creating a content of a type with fields, the AI asks for the required ones one at a time, then whether to fill in the others too, and creates a draft, which can stay incomplete: publishing it, or changing it once online, needs the required fields filled in and the other rules of ACF, as in its editor. The rows of a repeater or a flexible content with a password field inside change only in place: the AI does not see the passwords, so it cannot add, remove or move those rows. The values are only for who can edit the content, never in the public REST API, without the "Show in REST API" setting of ACF; password fields stay out.

With a group of tools of its own, ACF, the AI agents also read and change what is made with ACF: the content types, taxonomies and field groups saved in the database, not the ones in code or only in local JSON files. They list them, read them, create them, update them and move them to the trash of ACF, in the format of its export, with the capability of ACF (administrators, unless changed), and read the settings of the field types before writing fields. A new content type or taxonomy needs a free name, as in the editor of ACF. In the chat, creating one waits for Confirm like the changes, as it works on the site at once. Every change is undone from the log: an update goes back to the export of before, with the same keys, so the values saved in contents are read again; a creation goes to the trash of ACF, and a trashed one comes back. Turn the group on only for who builds the site, usually through MCP.

With ACF fields turned on in the Knowledge of the chatbot (it is off by default), it also gives the fields to the Barrio Suite chatbot, which answers the visitors from the contents of the site. It gives all of them, also the ones the theme does not show, such as internal notes: turn it on only when nothing in the fields is confidential. They are the values of the fields of each content, and of its ACF blocks without a template, as on a headless site, where the text of a page is almost all there and the content of the editor does not show it. Each field is a line with its label and its value, inside groups, repeaters and flexible contents too, with the labels of the choices, the titles of related contents and the names of terms. Password fields, images, files, colors, users and true or false fields stay out of these lines. Blocks with a template are already in the text of the page, as the visitors see them. With Linked documents on too, the PDF, DOCX, TXT and MD files of the media library chosen in File and Gallery fields, or linked in WYSIWYG, Link and URL fields, are read as those linked in the text of the page.

It works with Advanced Custom Fields, ACF PRO and Secure Custom Fields (repeaters, flexible contents, galleries and blocks need ACF PRO or Secure Custom Fields). The AI agents need ACF 5.11 or later, and their ACF group ACF 6.1 or later. Without one of them, or with the Columns, AI agents and Chatbot modules off, it does nothing.

It needs Barrio Suite.

== Changelog ==

= 1.0.0 =
* Chatbot: the fields are read only with ACF fields turned on in Knowledge, off by default because they include those the theme does not show.
* AI agents: the ACF group needs ACF 6.1; creating a content type, a taxonomy or a field group in the chat waits for Confirm; the rows of a repeater with a password inside are not added, removed or moved.
* It needs Barrio Suite 1.0.0: with an older one it does nothing and says so.

= 0.1.7 =
* Chatbot: the fields of each content, and of its ACF blocks without a template, are part of what the chatbot knows; of the contents a field links to, only the published ones without a password.

= 0.1.6 =
* AI agents: the Tools card says what the switches of ACF allow, and the tools offer only the content types the user can edit.

= 0.1.5 =
* No changes: released with Barrio Suite 0.1.5.

= 0.1.4 =
* AI agents: two fields with the same name in the same list are refused, the confirmation of a change to a field group shows only what changes, and the list of the field types is given only to the users who can manage ACF.

= 0.1.3 =
* AI agents: through MCP and in the chat they read and fill in the fields of Advanced Custom Fields, and with a group of tools of its own create and change the content types, taxonomies and field groups of ACF.

= 0.1.2 =
* First release.
