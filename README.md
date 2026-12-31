# Datalix for Paymenter

Sell KVM servers, game servers, object storage and Nextcloud of [Datalix](https://datalix.com) in your own shop, under your own name.

<!-- cover -->
![Datalix for Paymenter: sell their machines under your name](art/cover.png)
<!-- /cover -->

- **Orders once.** Every order carries a name of its own, so a lost answer never becomes a second server.
- **Renews by itself.** Paymenter only moves a date when a customer pays. This extension makes the server at Datalix last just as long, looks before it pays, and never pays twice for one silence.
- **Nobody pays for who does not pay.** Without a payment the server stops, its page closes and it is not renewed.
- **A page for the customer:** state, start, restart, shut down, access data, names of addresses, a fresh system. In seven languages, in the colours of your shop.
- **A list for you:** what is rented, until when it is paid on both sides, and what needs a person.
- **Your key stays with you.** The browser never talks to Datalix and never sees it.

<!-- pictures -->
## In pictures

### One more kind of server

Datalix stands beside the others when you add a server. Type your key, and the test says whether it works.

![The form for a new server in the admin area](art/page.webp)

<!-- /pictures -->

## Install

<!-- way -->
The short way is one press on our page [Bloxent](https://github.com/bloxent/paymenter-bloxent), or `blx shop install datalix` on the command line. By hand:
<!-- /way -->

1. Put the folder `Datalix` into `extensions/Servers` of your Paymenter (1.6 or newer, PHP 8.3 or newer), or upload the zip in the admin area.
2. Make an API key in the Datalix customer area. Your account there needs a country for its bills and enough credit.
3. Admin area, Servers, new server, Datalix, enter the key.
4. In a product choose the server, what you sell and the package. Prices must repeat (monthly for example), and "allow quantity" must be off.

## Good to know

- Datalix deletes a server 3 to 5 days after its time ran out, Paymenter waits 14. "Extra days" in the settings keep it longer; you pay for them.
- Nothing can be given back early there. When a service ends, the server stops and is not renewed.
- Datalix takes at least 30 days for an order and 15 for a renewal, so a weekly price costs you more than it seems.
- Changing to a larger package, dedicated servers, domains and the console in the browser are not part of this version.

## What was tried

72 checks run against an imitation of Datalix made from its public description: orders, lost answers, no credit, renewals, late payments, the page and who may see it. **It was not tried with a real Datalix account yet.** Begin with one cheap server, and tell us how it went.

Bloxent by [Zrzur](https://zrzur.com). Not made or supported by Datalix or Paymenter.
