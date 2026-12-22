=== Barrio WhatsApp Router ===
Contributors: hellobarrio
Tags: whatsapp, ai, chat, agents, messaging
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

One WhatsApp number for many WordPress sites: each message goes to the site and user its number is linked to.

== Description ==

The router holds the WhatsApp number (the Cloud API of the WhatsApp Business Platform) and its token: the sites never talk to Meta. Each site has a connection key made here and pasted in the site; a user of the site links their WhatsApp number from the site, and from then on the router sends every message of that number to that site, as that user, and turns the answers of the site into WhatsApp messages. A site has one number, of one of its users, and a number can be linked to many sites: the messages go to the site used last, and /cambia-sito lists the others.

The sites are WordPress sites with Barrio Suite and its Barrio Suite WhatsApp extension, where the messages reach the chat of the AI agents with the permissions of the linked user. The router does not need Barrio Suite and has no AI: it only speaks the signed protocol below, so any site that speaks it can be added.

It needs https, the mbstring extension of PHP, MySQL or MariaDB (the queue uses `GET_LOCK()`), and a site that can call itself: each message is worked in a request of the router to itself, with WP-Cron one minute later if that request does not start. Behind a proxy that ends https, PHP must know it (`is_ssl()`), or the router refuses the requests of the sites: a notice in Settings → WhatsApp says so.

= Setup =

1. In Meta for Developers, an app with the WhatsApp product and a number, a permanent token of a system user with the `whatsapp_business_messaging` permission, and the app secret.
2. A template for the link, of the utility category, with two parameters in this order, the name of the user and the name of the site, and two quick reply buttons, Link and Not me, in this order. For example `collega_whatsapp`, in Italian (`it`): "Ciao {{1}}, è stato chiesto di collegare questo numero al sito {{2}}, per usare da WhatsApp la chat degli Agenti AI. Tocca Collega per confermare, o Non sono io se non ti riguarda. La richiesta vale 24 ore." with the buttons "Collega" and "Non sono io".
3. Settings → WhatsApp, in the Settings tab: the phone number ID, the number as the sites show it, the token, the app secret, the name and the language of the template, and, if you want, the support contact (an email address or a link) for the errors. The token and the secret are never shown again: leave them empty to keep them. Copy the callback URL and the verify token in the WhatsApp configuration of the app and subscribe the webhook to `messages`. Test sends the `hello_world` template of Meta to a number: with the test number of Meta, a number verified in the app.
4. Add site, in the Sites tab, with its name (as WhatsApp shows it) and its https address, gives the connection key once: paste it in the site, in the WhatsApp card of Barrio → AI → Agents.

The Sites tab lists the sites with their linked number, with Delete, which unlinks its number and tells the site, and the Numbers tab the numbers with their site, user and status, with Unlink: both search, sort and show 20 rows a page. The user is the name the site gave when it asked for the link. Numbers are searched by number, site or user. Below the callback URL, the Settings tab says when the last message from Meta came, within the last day.

= On WhatsApp =

A linked number writes as in the chat of its site, sends photos, videos and documents and taps the buttons. Photos, videos and documents sent together (WhatsApp sends one message for each) reach the site as one message, with the captions and the texts that follow them, up to 10 files and 20 MB: the router waits until the last message of the number is 3 seconds old. A file beyond that does not arrive, and the router says so, but its caption still goes with the texts. A text alone goes at once. Writing while the site waits for Confirm cancels what waits, and the text is the answer, unless it is a short yes, such as "ok" or "sì", which the site takes for Confirm. Three commands, in any case and with a space for the dash: /nuova starts a new conversation, /cambia-sito lists the 10 sites of the number used last (followed by a text, the sites with that text in their name, and with only one it switches to it at once), /scollega, also without the slash, unlinks the number from the site in use. Without the slash the other two go to the site like any text, because they can be the answer to a question. Voice messages, places, contacts and stickers get a fixed answer. Reactions, the messages WhatsApp does not hand to the Cloud API (`unsupported`, such as the one that comes with an album) and the events of Meta (such as `system` and `request_welcome`) get none. An `unsupported` message waits like a photo, but until the last message of the number is 15 seconds old, so that photos in HD, which come later, still reach the site together with their caption. The type of each message that does not go to the site, except reactions, and the error code of Meta go in the PHP error log of the router ("a message of type unsupported/album did not go to the site (error 131051)"), never the content. A message WhatsApp refuses to send goes there too, with its type and the error of Meta. Meta leaves out the phone number of who has a username and has not been in touch with the number of the router for 30 days: the router knows them from their WhatsApp ID, saved with the link at their first message with both. Without it the message cannot be answered, and only its type goes in the log ("a message of type text came without a phone number, from a WhatsApp user no link knows"). A message that arrives more than a day after it was sent is ignored. A number that is not linked gets an answer only for a message a person writes or sends (texts, files, audio, places, contacts, stickers, buttons), one a day, with where to link it; while its link waits for Link, one a day telling to tap Link in the message above. Each of these answers goes in the log with the type of the message ("a message of type text got the answer for a number that is not linked", or "waiting for Link").

An error of Barrio Suite below 500 (a step still running, a permission missing, the AI not set up, a file beyond the upload limit of the site) comes with the text of the site. Any other error (Google, the server of the site, a wrong signature, the extension turned off, a firewall) or a site that does not answer comes as a fixed text, "try again in a few minutes", with the support contact of the settings or, without one, telling to write to who manages the site; the code and the text of the error go in the PHP error log of the router, never what the user wrote.

== Protocol ==

= Key and signature =

The connection key is the JSON `{"router": "…", "site": 1, "secret": "…"}` in base64url: `router` is the REST address of the router (`rest_url()`, which works without pretty permalinks), `site` the ID of the site in the router, `secret` 64 hexadecimal characters.

Every request between the router and a site, both ways, is a JSON body with four headers:

* `X-Barrio-Site`: the ID of the site.
* `X-Barrio-Time`: the Unix time of the request.
* `X-Barrio-Nonce`: a random string, 32 hexadecimal characters.
* `X-Barrio-Signature`: HMAC-SHA256 in hexadecimal, with the secret, of the method in capitals, the REST route (`/barrio-whatsapp/v1/links`, not the address), the time, the nonce and the body, joined by a newline.

The receiver refuses with 401 (`hb_whatsapp_signature` in the router, `barrio_whatsapp_signature` in the site) a request outside https, more than five minutes from its clock either way, with a wrong signature or with a nonce already received (kept ten minutes).

When a message carries files, the request to the site is `multipart/form-data`: the JSON in the field `json`, which is what is signed, and each file in its own field (`file0`), with `files` in the JSON giving the SHA-256 of each file by field. The site checks them too.

= From the site to the router =

`POST {router}barrio-whatsapp/v1/links` with `phone` (E.164 with the `+`), `user` (the ID of the user on the site) and `name` (the display name of the user, for the message and for the Numbers tab, where it is kept with the user, without what WhatsApp would turn into a link: no `https://`, and a space after the dot of a domain) asks to link a number: the router sends the template, whose buttons carry `link:{user}:{token}` and `deny:{user}:{token}` (32 hexadecimal characters), valid for 24 hours. A site has one number: while it has one, linked or waiting for Link, a link is refused, except Send again for the same number (a wait that expired is replaced). The site asks only when it has no number: a number still linked here is an unlink that did not arrive, and the site unlinks all and asks again. It answers 201 with `phone`, `expires` (Unix time) and `number` (the number of the router, to show on the site), or:

* 400 `hb_whatsapp_name`: no name.
* 409 `hb_whatsapp_taken`: the site already has a number, linked, or another one waiting for Link.
* 429 `hb_whatsapp_denied`: who has the number tapped Not me for this site in the last 30 days. Only deleting the site from the router and adding it again lifts it before.
* 429 `hb_whatsapp_limit`: more than 5 templates in a day for the site, or 3 for the number on all the sites, Send again included. The number is shared by all the sites: the limit keeps it from being reported as spam.
* 500 `hb_whatsapp_save`: the database did not save the link.
* 503 `hb_whatsapp_meta`: WhatsApp is not set up on the router; 502 `hb_whatsapp_meta` with the error of Meta.

`DELETE {router}barrio-whatsapp/v1/links` with `user`, or with `all` set to true, unlinks the number of the site, linked or waiting, of that user or of anyone: 200 with `unlinked` (how many), 400 `hb_whatsapp_invalid` with neither. The site already knows, so it is not told.

= From the router to the site =

`POST {url}/?rest_route=/barrio/v1/whatsapp`, signed with the route `/barrio/v1/whatsapp`, with a timeout of 120 seconds. The JSON has `event`, `phone` and `user`, which the site checks, and:

* `linked`: Link was tapped. The site links the number if it is the one waiting for that user: 200, or 409 `barrio_whatsapp_pending`, and the router puts the link back as it was.
* `unlinked`: the number is no longer linked to the user, or no longer waiting (Not me, Unlink in the router, /scollega, a site deleted), with a timeout of 15 seconds. Always 200.
* `message`: `text`, and the files: the photos, videos and documents sent together, with their captions and the texts between them joined by a newline, also the captions of the files that did not arrive. Without a text the site writes its own; with neither a text nor a file nothing goes. Answers a step of the chat; while the chat waits for Confirm, a short yes confirms like the button, and any other message cancels what waits and is its answer.
* `continue`: the next step, when the last one ended with `next` set to `model`.
* `confirm`: `confirm` (true for Confirm, false for Cancel) and `wait`, the wait the buttons were made for, an integer the site gives with the step. Answers a step; an old wait, also of a conversation before, is a 409 `barrio_agents_chat_expired`.
* `undo`: `log`, the line of the log to undo. Answers 200 when undone, with `undone` and `change`, what was undone in words ("Create a banner: Sale"), which the router writes on WhatsApp, followed by `notice` when there is one (some code WordPress did not let the user put back). When later changes to the same objects would be lost too, nothing is undone yet: the answer is a step of the chat waiting for Confirm of Undo your changes, with what goes back and what is lost too in its lines, which the router shows like any other step.
* `new`: the next message starts a new conversation. Answers 200.

For any event but `linked` and `unlinked`, a user who no longer has that number or can no longer use the chat answers 410 `barrio_whatsapp_unlinked`, and the router removes the link. Other errors (400 `barrio_whatsapp_invalid`, those of the chat, such as 409 while a step is still running) come back with their code and message: below 500 the router writes on WhatsApp the message of a code that starts with `barrio_`, except `barrio_whatsapp_signature` and `barrio_whatsapp_invalid`; for the others, from 500 on, and if the site does not answer, a fixed text with the support contact. A tap on Link that the site refuses is answered the same way.

A step is the answer of the chat of the site: `messages`, a list of `{role: "model", text}`, of choices `{text, choices}` (from 2 to 10 answers of at most 20 characters), of the tools called `{calls: [{name, label, title, status, message, link, undo}]}` (`label` what was done and to what, `title` only what it touched, optional; `status` is `ok`, `error`, `denied` or `cancelled`; `undo` the line of the log), of images `{images: [{title, url, file}]}` (`file` a JPEG or PNG up to 5 MB, or null) and of the sources of a web search `{sources: [{title, url}]}`; then `confirm`, the tools waiting for Confirm (`{label, lines}`, `lines` what each changes in words, `[{label, value, whole}]`, optional; `whole`, true for an address, a link or code, optional: the user reads it all before confirming), `wait`, and `next`: `model` (the router asks for the next step, at most 30 steps for a message: then it writes the error text with the support contact), `confirm` or `user`.

= On WhatsApp =

* The text of the model is one message, split beyond 4,096 characters.
* Choices: reply buttons up to three, a list up to ten. A tap is a `message` with the answer as its text.
* Tools: the successful reads without Undo are left out, because in the chat they would only be noise; a change undone from the chat (`undo-change`) has its line. The others are one line each with the link to what they changed, then an Undo button for one change, a list for more, each row with the title of what it touched (cut in the middle beyond 24 characters, where the names of the files of WhatsApp differ) and the whole line below.
* Images: one with its title as caption, from two to ten in a carousel with an Open button each, the others (such as WebP) as links in the text. WhatsApp downloads them from the site.
* Sources of a web search: one line with their titles (the names of the sites), without the long links of Google, at the end of the next text of the model in the same run of steps, or alone after the last step.
* Tools waiting for Confirm: one message with the Confirm and Cancel buttons, a line each with what it changes indented below, within the 1,024 characters of the message: first the longest values are shortened with "…", down to 40 characters, then the last lines give way to "and more", but never those with `whole`: when they alone go beyond the message, everything goes before it, as text, up to 12,288 characters a line, and the message has only the buttons. The last text of the model, which says what is about to happen, goes above in the same message when it leaves at least half of it to the tools.

The IDs of the buttons carry the site, because an old message can be tapped after switching site: `choice:{site}:{n}`, `confirm:{site}:{wait}`, `cancel:{site}:{wait}`, `undo:{site}:{log}`, `site:{site}` (the list of /cambia-sito).

= From Meta to the router =

`GET {router}barrio-whatsapp/v1/webhook` answers `hub.challenge` as plain text when `hub.mode` is `subscribe` and `hub.verify_token` is the verify token, 403 otherwise.

`POST {router}barrio-whatsapp/v1/webhook` must carry `X-Hub-Signature-256` with the app secret (401 otherwise). It takes the `messages` of the number of the router, puts each one in the queue once (by its ID: Meta sends a webhook again until it gets 200) and answers 200 at once, or 500 when the database did not take one, so that Meta sends it again. Of the statuses of the messages sent, only `failed` counts: a line in the PHP log with the code of the error of Meta, without number or text.

The queue is worked by `POST {router}barrio-whatsapp/v1/queue` with `phone`, which the router sends to itself, signed like the webhooks of Meta, without waiting for it, and by the WP-Cron event `hb_whatsapp_queue` one minute later if it does not start. One number at a time (a lock per number), in the order the messages arrived. When the first message in the queue is a photo, a video, a document or an `unsupported` message, the router waits until the last message of the number is 3 seconds old (15 with an `unsupported` message in the queue), then sends it with the texts and files that follow it as one `message`, up to a command, a tap or another type. A message leaves the queue before it goes to the site and is never sent again: a step repeated would run its tools twice. From when the router takes a message of a linked number (also while it waits for an album and downloads the files) until its last answer, WhatsApp shows the message read and "typing", which Meta hides at the first message sent or after 25 seconds: the router sends it again after the messages of a step when another step follows, and every 20 seconds during a request to the site, from the progress of cURL (without cURL it goes off after 25 seconds). After an error of Meta it stops sending it again for that request, so that the answer of the site does not wait.

== Data ==

* The option `hb_whatsapp` (not autoloaded): the phone number ID, the number, the token, the app secret, the verify token, the name and the language of the template, the support contact. The token and the app secret are encrypted with a key from the salts of WordPress: if the salts change, enter them again.
* `{prefix}hb_whatsapp_sites`: name, address and secret of each site, encrypted like the token: if the salts change, add the site again and paste its new key in the site.
* `{prefix}hb_whatsapp_links`: the number, the site and the user (ID and display name) of each link, one per site, the WhatsApp ID of the user (`user_id` of Meta, which never goes to the site), the hash of the token and its expiry while it waits for Link (deleted once expired, every day), when it was linked and used last.
* `{prefix}hb_whatsapp_messages`: the ID and the number of each message received, its content only while it waits in the queue. Deleted after one day.
* Transients: the nonces received, the notices of the settings page and the answers of the day to numbers that are not linked or wait for Link, the counts of the link messages of the day for each site and for each number (its hash), the numbers (their hash) that tapped Not me for a site, for 30 days, a new key, encrypted, until it is shown.

All prefixed `hb_whatsapp`, so the router can sit on a site with Barrio Suite. Deleting the plugin from Plugins removes the tables, the options, the transients and the cron events, on every site of a network.

== External services ==

= WhatsApp Business Platform (Meta) =

The Cloud API (graph.facebook.com), with the token saved in Settings → WhatsApp, and only after it is saved. The router sends the messages for the linked numbers (the answers of the sites, the addresses of their images, which WhatsApp downloads, the template with Link and Not me, with the names of the user and of the site, and Test), marks the messages received as read with "typing", and downloads the photos, videos and documents they carry. Meta sends to the webhook what the numbers write. WhatsApp Business terms: https://www.whatsapp.com/legal/business-terms – WhatsApp privacy policy: https://www.whatsapp.com/legal/privacy-policy

= The linked sites =

Each site added in Settings → WhatsApp, at its address. The router sends to a site what a number linked to one of its users writes, with its photos, videos and documents and the buttons tapped, and the links and unlinks of its numbers; the site answers with the steps of its chat, as above.

== Changelog ==

= 0.1.0 =
* First release.
