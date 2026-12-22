=== Barrio Suite Migration ===
Contributors: hellobarrio
Tags: migration, import, forms, seo, popups
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Moves the data of Suite Barrio, the previous plugin, to Barrio Suite, one module at a time.

== Description ==

Migrate from Barrio → Migration, which administrators see while there is something to migrate. One step per module, in the right order: forms, SEO, company details, popups, banners, opening hours, blocks, ordering, duplication, columns, alt text and analytics. Each step has a dry run, which shows the counts and the warnings without saving anything, then Migrate, which opens after the dry run. Every step can be run again: what Barrio Suite already has stays as it is. The page reads the module switches of Suite Barrio, so Suite Barrio stays active, with its modules on, until the last step is migrated.

Forms keep their ID, one form per request; old shortcodes in contents, term descriptions, meta, widgets and popups are rewritten to `[barrio_form]` once every form is migrated; uploaded files move to the protected folder; IP addresses, user agents and referrers are not imported. The SEO of contents and terms goes in blocks of 2,000 IDs, one per request.

A form moves whole or not at all: one with tens of thousands of entries can take minutes, and a request stopped by the time limit of the server leaves nothing behind but never ends. Then raise `max_execution_time` and the timeout of the proxy, or migrate that form from the command line, where there is no limit, and go on from the page. With WP-CLI, for the form with ID 3: `wp eval 'print_r( barrio_migration_run( false, [ 3 ], false ) );'`.

Until a module of Suite Barrio is migrated, the extension keeps the same module of Barrio Suite off, so the site does not get meta tags, popups, Duplicate links, Columns buttons or the GraphQL types twice. At the end of each step the module of Suite Barrio turns off and the one of Barrio Suite on. Company details come from Info Azienda first, then from the SEO schema where Info Azienda has nothing: they only fill the empty fields. When the migration is done, delete the extension. Deleted halfway, it turns the modules it kept off on again, except those Suite Barrio still has on; what was already migrated stays, and is not migrated twice if the extension comes back.

It needs Barrio Suite.

== Changelog ==

= 1.0.0 =
* The shortcodes of the forms in popups and term descriptions are rewritten too.
* The SEO moves in blocks, so it ends also on sites with tens of thousands of contents.
* Deleted halfway, it turns on again the modules it kept off.
* It needs Barrio Suite 1.0.0: with an older one it does nothing and says so.

= 0.1.7 =
* Blocks: Page Break is turned off for the roles the prototype did not allow it to, like the other blocks.
* The warnings name the new Barrio → AI → Settings page.

= 0.1.6 =
* Opening hours and ordering copied from the prototype tell a headless frontend, like a change made in their pages.

= 0.1.5 =
* No changes: released with Barrio Suite 0.1.5.

= 0.1.4 =
* No changes: released with Barrio Suite 0.1.4.

= 0.1.3 =
* No changes: released with Barrio Suite 0.1.3.

= 0.1.2 =
* A Columns step: the columns of Suite Barrio become those of the Columns module, which stays off until they are migrated.
* Form file fields get only the file types that the forms accept.

= 0.1.1 =
* A step stays to be migrated as long as its data is in the database, also with Suite Barrio deactivated.
* The dry run says Migratable instead of Migrated, and popups and banners without records have nothing to migrate.

= 0.1.0 =
* First release.
