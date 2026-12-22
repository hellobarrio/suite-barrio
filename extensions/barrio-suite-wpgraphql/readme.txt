=== Barrio Suite WPGraphQL ===
Contributors: hellobarrio
Tags: graphql, headless, forms, seo, popup
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The Barrio Suite forms, SEO, popups, banners, opening hours, company details and chatbot in WPGraphQL, for headless frontends.

== Description ==

Adds the Barrio Suite modules to the WPGraphQL schema, with the conventions of WPGraphQL and of plugins such as Yoast SEO and Gravity Forms: the `hb` prefix, `databaseId`, enums and dates in ISO 8601.

* forms: `hbForm`, `hbForms` and `hbSubmitForm`. Submissions go through the same pipeline as the REST API, spam checks and file checks included, and a rejected one comes back with an error for each field; `isOpen` is false when the form is closed, so the frontend can say so instead of showing the fields;
* SEO: `seo` on every public content type and taxonomy, `hbSeoSettings`, `hbSeoSchema`, `hbSitemap`, `hbRedirects`, `hbLlms` and `hbLlmsFull`, with the same data as the head, the sitemap and llms.txt of WordPress;
* popups, banners and opening hours: `hbPopup`, `hbBanner` and `hbOpeningHours`, the same popup, banner and hours as on WordPress: the days before a popup comes back, the period of popups and banners, the current and the usual week, the special days with their notes and the hours as HH:MM;
* company details: `hbCompanyInfo`, the name, contacts, legal data, offices and profiles of Barrio → Company details;
* chatbot: `hbChatbot`, the texts of the chat, and `hbAskChatbot`, the questions of the visitors, with the same answers and limits as the chatbot on WordPress.

Each part only works while its Barrio Suite module is on. Without WPGraphQL there is no schema.

In Barrio → Settings, "Headless frontend" has the address of the headless site, its revalidation token and a button to clear its cache by hand. In GraphQL the links of the SEO data (canonical, JSON-LD, llms.txt) and of the answers of the chatbot point to that address; images stay on WordPress. When something the site shows changes (a page or a post, the alt text of an image attached to it, a menu, a form, the SEO, a popup or a banner, also when its period starts or ends, the opening hours, the company details, the chatbot, the order of a list), WordPress asks the frontend to clear its cache at `/api/revalidate/`, at the end of the request, with the cache tags of Suite Barrio and the token, which the frontend can check. If the frontend does not answer or refuses the request, the tags it did not get are sent again with the next request, once by themselves five minutes later, or with Retry, and until then the card shows how many there are and the error. The same fields are a step of the launch guide, done when the address is saved and no tag is waiting. The token is saved encrypted, and does not follow a redirect to another host. With PHP-FPM or LiteSpeed who saves does not wait for the frontend; on other servers they wait two seconds at most for each call.

Frontends written for the previous Suite Barrio plugin keep the shape of their queries, with new names and some new values: the porting guide is `docs/graphql-porting.md` in https://github.com/hellobarrio/suite-barrio (branch `main`).

It needs Barrio Suite and WPGraphQL (https://wordpress.org/plugins/wp-graphql/). Deleting the extension removes the address and the token of the frontend.

== External services ==

This extension uses no third-party service. When an administrator writes the address of the headless frontend in Barrio → Settings, the server calls that address at `/api/revalidate/` each time something the frontend shows changes, and sends the cache tags of what changed (such as `wp:uri:about`, `wp:menu`, `form_3`) and, in the `Authorization` header, the revalidation token written in the same card. No data of visitors is sent. Without an address no request leaves the site.

== Changelog ==

= 1.0.0 =
* `HbForm` has `isOpen`, false when the form is closed.
* `hbSitemap` works on sites with tens of thousands of addresses.
* Headless frontend: the token is saved encrypted and is not sent to another host after a redirect, saving a content waits for the frontend at most 2 seconds, and a page with a new address refreshes its child pages too.
* Deleting the extension removes the address and the token of the frontend.
* It needs Barrio Suite 1.0.0: with an older one it does nothing and says so.

= 0.1.7 =
* Chatbot: `hbChatbot`, the texts of the chat, and the `hbAskChatbot` mutation, with the same answers and limits as the chatbot on WordPress. The links of the answers point to the frontend, and a change of the chatbot revalidates the `wp:chatbot` tag.

= 0.1.6 =
* Forms: `HbForm` has `versionId` and `hbSubmitForm` takes it, optional, so the entry records the version the visitor read.
* Revalidation: the tags the frontend did not receive are sent again, once after 5 minutes or with Retry in the Headless frontend card, which says how many are waiting; a changed term revalidates its page.
* Launch guide: a step for the address of the frontend.
* `hbForms` and the exception to the IP limit of the forms ask for a user who writes any content type, not only posts.

= 0.1.5 =
* No changes: released with Barrio Suite 0.1.5.

= 0.1.4 =
* In a multisite network the revalidation call to the frontend does not reach private hosts.

= 0.1.3 =
* `hbSeoSchema` returns an object with `jsonLd`, like the other `hb*` fields: frontends read `hbSeoSchema { jsonLd }` instead of a string.
* `hbOpeningHours` no longer has `displayName`: remove it from the queries of the frontend before updating.

= 0.1.2 =
* GraphQL requests no longer look for the frontend settings in the database until the frontend is configured.

= 0.1.1 =
* No changes: released with Barrio Suite 0.1.1.

= 0.1.0 =
* First release.
