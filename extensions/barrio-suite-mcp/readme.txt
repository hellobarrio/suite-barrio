=== Barrio Suite MCP ===
Contributors: hellobarrio
Tags: mcp, ai, claude, abilities, agents
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

The MCP server of the Barrio Suite AI agents: Claude and other AI clients read and change the site with the permissions of who connects.

== Description ==

Adds a server at `/wp-json/barrio/mcp` to the MCP Adapter plugin. Its tools are the abilities of the Barrio Suite AI agents: contents, media, menus, the theme, SEO, forms, popups, banners, opening hours, company details, analytics and the site.

* The server shows no tools until a group is turned on for MCP in the AI agents settings of Barrio Suite, which has other switches for the chat. Writing has its own switch in each group, and contents have one more for publishing.
* Every user connects with an application password, better a user only for the AI. The AI acts with the permissions of that user: an editor who cannot manage the SEO does not get its tools, nor changes it through the AI.
* New contents are drafts, contents go to the trash and keep their revisions, and every call is logged.
* The abilities stay private: the default server of the MCP Adapter does not show them.

Any MCP client with the HTTP transport that sends a header can connect: the address of the server and `Authorization: Basic <base64 of user:application-password>`. Clients that sign in only with OAuth cannot. For example Claude Code:

`claude mcp add --transport http barrio-example-com https://example.com/wp-json/barrio/mcp --header "Authorization: Basic <base64 of user:application-password>"`

The name of the server comes from the address of the site, so Claude Code can connect to more sites. Barrio → AI → Agents shows the address of the server and this command, and installs MCP Adapter with one click.

It needs Barrio Suite and the MCP Adapter plugin, 0.7 or later. Without MCP Adapter it does nothing, and with an older version Barrio → AI → Agents asks to update it.

== External services ==

This extension calls no external service. The AI client that connects to the site (for example Claude Code) reads what its tools return and sends it to its provider, under the terms of that client: which data it can read depends on the groups turned on for MCP and on the permissions of the user it connects with.

== Changelog ==

= 1.0.0 =
* It needs MCP Adapter 0.7: with an older one it asks to update it, and no longer breaks the other MCP servers of the site.
* It needs Barrio Suite 1.0.0: with an older one it does nothing and says so.

= 0.1.7 =
* No changes: released with Barrio Suite 0.1.7.

= 0.1.6 =
* No changes: released with Barrio Suite 0.1.6.

= 0.1.5 =
* No changes: released with Barrio Suite 0.1.5.

= 0.1.4 =
* Every user connects with an application password and the permissions of their role, and the server lists only the tools that user can use.

= 0.1.3 =
* First release.
