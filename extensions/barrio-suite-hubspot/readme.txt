=== Barrio Suite HubSpot ===
Contributors: hellobarrio
Tags: hubspot, crm, forms
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends who fills in a Barrio Suite form to a HubSpot form, with the privacy consent and the subscription.

== Description ==

Choose, form by form, the HubSpot form (one per language), the contact properties and their fields, the privacy consent field and, if you want, a subscription type with its consent field. HubSpot creates the contact or updates it, records the consent with the text of the field, and links the entry to the visitor's tracked visits through the `hubspotutk` cookie, when the visitor has it. A headless frontend sends that cookie as the `_barrio_hutk` value. The result of every submission is in the entry history.

The HubSpot account ID goes in Barrio → Forms → Settings. No API key is needed.

It needs Barrio Suite.

== External services ==

This extension sends data to HubSpot, and only for the forms where you turn it on: after each entry, the fields you chose, the consent texts, the page address and the `hubspotutk` cookie go to `https://api.hsforms.com/submissions/v3/integration/submit/`. HubSpot terms: https://legal.hubspot.com/terms-of-service — privacy: https://legal.hubspot.com/privacy-policy

== Changelog ==

= 1.0.0 =
* It needs Barrio Suite 1.0.0: with an older one it does nothing and says so.

= 0.1.7 =
* No changes: released with Barrio Suite 0.1.7.

= 0.1.6 =
* A suggested text for the privacy policy of the site, in Settings → Privacy.

= 0.1.5 =
* No changes: released with Barrio Suite 0.1.5.

= 0.1.4 =
* No changes: released with Barrio Suite 0.1.4.

= 0.1.3 =
* No changes: released with Barrio Suite 0.1.3.

= 0.1.2 =
* No changes: released with Barrio Suite 0.1.2.

= 0.1.1 =
* Its logo in the integrations of the forms.

= 0.1.0 =
* First release.
