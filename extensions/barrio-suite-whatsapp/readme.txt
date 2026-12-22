=== Barrio Suite WhatsApp ===
Contributors: hellobarrio
Tags: whatsapp, ai, chat, agents, messaging
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Write to the chat of the Barrio Suite AI agents from WhatsApp, with the permissions of the linked user, through a Barrio WhatsApp Router.

== Description ==

On WhatsApp the chat works as in Barrio → AI → Chat: the same tools and switches of the chat, Confirm before what goes online, the log (with WhatsApp as the channel) and Undo, with the permissions of the user the number is linked to. The conversations of WhatsApp are its own: the page of the chat does not show them, nor does WhatsApp go on with those of the page, but the AI searches both for what the user said before. The site never talks to WhatsApp: a Barrio WhatsApp Router, another plugin on another site with one WhatsApp number for many sites, receives the messages and sends them to the site, signed.

* In the router, Settings → WhatsApp → Add site gives a connection key. Who manages the AI agents pastes it in the WhatsApp card of Barrio → AI → Agents.
* A site has one WhatsApp number, linked by a user who can use the chat from the WhatsApp card at the top of the Chat, the only place where it shows: the router sends a WhatsApp message with Link and Not me, and the number is linked when Link is tapped, and the user gets an email that says so, with the number. The request lasts 24 hours; after Not me the site cannot ask that number again for 30 days. There every user who can use the chat sees who linked the number and unlinks it, also when another user linked it: to change the number, unlink the one in use, then link the new one.
* On WhatsApp, write as in the chat and send photos, videos and documents, which become attachments of the chat: sent together, they arrive as one message with their captions. Choices, Confirm and Cancel, and Undo are buttons under the messages, and Undo asks for Confirm first, with what goes back, when later changes to the same objects would be lost too; a short yes written instead of Confirm, such as "ok" or "sì", confirms like the button, and any other message cancels what waits. To undo a change made elsewhere, such as in the page of the chat, ask the AI: it lists your changes and undoes them after Confirm. /nuova starts a new conversation, and so does a message after 24 hours without messages, because the AI gets the whole conversation at each step, and finds what was said before by searching the earlier conversations; /cambia-sito goes to another site linked to the same number (followed by a text, to the sites with it in their name), and /scollega unlinks the number from the site in use: the AI knows them and suggests them.
* A number is unlinked from the site, from the router, from WhatsApp, and by itself when its user is deleted or can no longer use the chat. Remove key in the WhatsApp card, and uninstalling the extension, unlink the number of the site and tell the router.
* The site accepts a request of the router only in https, signed with the key, within five minutes and once, and only for a user with that number linked who can use the chat. Behind a proxy that ends https, the server must tell PHP that the request is in https: otherwise every request is refused, and the WhatsApp card says so.

It needs Barrio Suite with the AI agents module on and its chat set up, and a Barrio WhatsApp Router with the key of the site. The router must be public, on a port WordPress allows (80, 443 or 8080, filter `http_allowed_safe_ports`); one on a private network needs the filter `http_request_host_is_external`.

== External services ==

The extension calls only the Barrio WhatsApp Router at the address in the connection key, and only after the key is pasted. Hellobarrio runs one for its clients, with its WhatsApp number. The router uses the WhatsApp Business Platform of Meta, so what goes through it also goes through Meta.

= Barrio WhatsApp Router =

* When a number is linked, the site sends the number, the ID and the display name of the user: the router puts the name and the name of the site in the WhatsApp message with Link and Not me, and keeps the name to show who linked the number in its Numbers tab.
* When a number is unlinked, from the site, with Remove key or uninstalling the extension, the site sends the ID of the user, or asks to unlink the number of the site.
* The router sends to the site what a linked number writes on WhatsApp, the photos, videos and documents it sends (up to 20 MB in a message; a file beyond the upload limit of the site is refused, and WhatsApp says the limit), and the buttons tapped. The site answers with each step of the chat, as the page of the chat receives it: the answers of the AI, its choices, the tools it called with their results, what the tools waiting for Confirm change in words, the link to what they changed and the Undo, and the images it shows with their addresses; to an Undo, what it took back, or the step that asks for Confirm.

The router keeps the linked numbers with their site and user, the messages only until they are passed to the site, and their IDs for one day, to skip the ones WhatsApp sends twice.

= WhatsApp Business Platform (Meta) =

The router sends to Meta the messages for the linked numbers, the addresses of the images on the site that WhatsApp shows (Meta downloads them from the site), and the message with Link and Not me; it receives from Meta what the linked numbers write. WhatsApp Business terms: https://www.whatsapp.com/legal/business-terms – WhatsApp privacy policy: https://www.whatsapp.com/legal/privacy-policy

== Data on the site ==

The option `barrio_whatsapp` keeps the address of the router, the ID and the secret of the site (encrypted) and the WhatsApp number of the router. For each user, per site: the linked number, the number waiting for Link with its expiry, and the conversation in use on WhatsApp. The conversations are kept with those of the chat, marked as WhatsApp, and deleted 90 days after their last message. Remove key and uninstalling the extension delete all of it, except the conversations. Tools → Export Personal Data has the number of the user, linked or waiting, and Tools → Erase Personal Data unlinks it, also in the router. Changing the password of the user does not unlink the number.

== Changelog ==

= 1.0.0 =
* An email tells the user when a number is linked to their account, and after Not me the site cannot ask that number again for 30 days.
* The number is in the export and in the erasure of the personal data.
* The card says when the server does not tell PHP that the site is in https.
* It needs Barrio Suite 1.0.0: with an older one it does nothing and says so.

= 0.1.7 =
* No changes: released with Barrio Suite 0.1.7.

= 0.1.6 =
* A suggested text for the privacy policy of the site, in Settings → Privacy.
* A test copy of the site (staging or development) does not write to the router.
* The router is always called as a public address, and an answer that is not JSON is an error.
* A message says when the router has sent too many link messages for the day.

= 0.1.5 =
* No changes: released with Barrio Suite 0.1.5.

= 0.1.4 =
* First release.
