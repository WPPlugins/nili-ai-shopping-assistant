=== Nili AI Shopping Assistant ===
Contributors: niliagent
Tags: woocommerce, ai, chatbot, product search, customer support
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

An AI assistant that answers only from your own products and pages, never from the open web. Recommends real products with real links.

== Description ==

Nili adds a shopping assistant to your store that has actually read your catalogue.

Ask it "do you have anything waterproof under $100?" and it answers from your products, with real links and images pulled from your own store, rather than inventing something plausible. Ask it about shipping and it answers from your shipping page. Ask it about anything else and it politely declines, because it is a shop assistant, not a search engine.

Nili is not supported on multisite. Connection settings are per site and editable by any site administrator, which is not a safe home for a shared credential.

**Why it does not make things up**

Most chat plugins hand your visitor's question straight to a general-purpose AI, which answers from whatever it learned on the internet. Nili reads your store first, then answers only from what it found. If the answer is not in your store, it says so.

**What it does**

* Reads your WooCommerce products, your pages, and any price lists or FAQs you upload
* Recommends real products, with the real permalink and image, never a guessed URL
* Lets shoppers search by photo: upload a picture, get the closest matches from your catalogue
* Streams answers as they are written, so it feels fast
* Refuses anything unrelated to your store
* Works on mobile, including staying above the on-screen keyboard
* Light and dark, your accent colour, your corner

**Nothing to sign up for**

There is no AI account to open and no key to find. Activate the plugin, press one button, and the assistant is connected. The free plan includes 50 answers a month, so you can see how it handles your own products before deciding anything. Nili also caps how many questions it answers per day, so a busy day cannot surprise you.

Stores with their own AI contract can point Nili at their own OpenAI or Azure account instead, by defining `NILI_PROVIDER` and `NILI_API_KEY` in `wp-config.php`.

**Built to stay out of the way**

The widget renders in a shadow root, so your theme cannot break it and it cannot break your theme. No jQuery, no framework, no build step.

== Installation ==

1. Install and activate the plugin.
2. You will land on a four-step setup screen.
3. Press "Switch it on". There is nothing to paste.
4. Click "Read my store" and wait for the progress bar.
5. Choose how it looks, beside a live preview of your own shop, and where it should appear: your whole site, or a single page while you try it out.

Cautious about a busy shop? Create a page called something like "Test Nili" and publish it, but leave it out of your menus so nothing links to it. On that last step choose "Just the pages I choose" and pick it. Only someone with the address can reach it, so you can try the assistant properly without a single shopper seeing it, and every other page carries on exactly as before.

== Frequently Asked Questions ==

= Do I need WooCommerce? =

No, but it is much more useful with it. Without WooCommerce, Nili still answers from your pages and uploaded files. With it, it knows your whole catalogue.

= How much does it cost to run? =

The free plan includes 50 answers a month. Beyond that, paid plans cover what the assistant uses, so there is no separate AI bill to watch. Nili also has a daily cap so the total stays predictable, and an off switch on the main screen.

= Can I use my own AI account? =

Yes, though there is no setting for it. It is configured in `wp-config.php`:

`define( 'NILI_PROVIDER', 'openai' );`
`define( 'NILI_API_KEY', 'your-key-here' );`

Keeping it there rather than in a settings field is deliberate: anyone who can administer a WordPress site can read a key saved in the database, whereas this keeps it in a file. Set a spending limit with your provider either way.

= Will it recommend products that are out of stock? =

It knows the stock state of every product it read and will say when something is unavailable. Re-read your store, or leave the automatic daily check on, to keep that current.

= What happens if the AI service is down? =

The visitor sees a short, plain error rather than a broken widget, and nothing is charged.

= Does it store my visitors' conversations? =

Conversations are held for 30 minutes so the assistant can follow a thread, then discarded. Thumbs-up and thumbs-down ratings are kept so you can see what is working. Visitor IP addresses are never stored, only a salted, one-way hash used for rate limiting.

= My site uses a page cache or a CDN. Will the widget break? =

No, including on Cloudflare. Caching is the normal case for a busy store, so the widget is built for it: it never relies on the security token printed into the page, because cached HTML serves the same token to every visitor until the cache entry expires. Instead it fetches a fresh one at runtime from a URL a cache cannot answer from a stored copy, and if that token is refused it retries as an ordinary guest rather than showing an error.

Product questions therefore work on a fully cached page. The one thing that needs a real signed-in session is a shopper asking about their own order, which is by design. Order details are never served to a request WordPress has not authenticated.

= I use Cloudflare. Is there anything to set? =

Nothing required. Two settings are worth knowing about:

* If you have a page rule that caches everything, purge the cache once after installing or updating, so visitors get the current widget rather than a stored copy of the previous one.
* Rocket Loader changes when scripts run. The widget is built to tolerate it, but if the assistant does not appear, switching Rocket Loader off for the page is the quickest way to confirm whether it is involved.

== External services ==

Nili sends data to one external service, Nili Cloud, operated by Sama Nova LLC at https://api.nili.chat. Nothing works without it unless you configure your own AI account, described under "Can I use my own AI account?" above.

**When it is contacted**

* Once, when you press "Switch it on" during setup, to register this site and receive its connection.
* Each time the assistant answers a shopper, to generate that answer.
* Each time your store is read or re-read, to turn your text into the form the assistant searches.
* When you send a message from the Help tab inside the plugin.

**What is sent**

* On registration: your site URL and site name.
* On each answer: the shopper's question, the handful of your own records the site has already matched to it, and an uploaded photo if the shopper attached one for that single request.
* On indexing: the text of the products, pages and files you chose to include.
* On a support message: what you typed, your reply address, and, only if you leave the box ticked, details about this installation such as WordPress and PHP versions.

**What is never sent**

Shopper IP addresses are converted to a one-way salted hash before they leave your site. Conversation history is held on your own server and discarded after 30 minutes. Your catalogue is stored on your own server, not ours.

Answers are generated by an enterprise AI provider under contract to Sama Nova LLC, in the United States. Your data is never used to train any model, and that is a term of the contract rather than a policy. The current provider is named in our privacy policy, linked below.

Terms of service: https://nili.chat/terms/
Privacy policy: https://nili.chat/privacy/

**Optional: your own AI account (OpenAI or Anthropic)**

Nili Cloud is the default and is all most stores use. If you would rather run the assistant on your own AI contract, you can point it at OpenAI or Anthropic instead, as described under "Can I use my own AI account?" above. This is off by default and is used only when you set it up yourself with your own key.

When configured this way, and only then, the plugin sends the shopper's question and the matched excerpts of your own catalogue directly to that provider to generate each answer, and sends your catalogue text to it during indexing. Nothing is sent to these providers unless you have entered your own key for one of them.

* OpenAI. Terms of use: https://openai.com/policies/terms-of-use . Privacy policy: https://openai.com/policies/privacy-policy .
* Anthropic. Terms of service: https://www.anthropic.com/legal/commercial-terms . Privacy policy: https://www.anthropic.com/legal/privacy .

**A note on the cookie notice**

The built-in consent manager recognises common third-party scripts, such as Google Analytics, Google Tag Manager and the Meta (Facebook) pixel, so it can hold them back until a visitor agrees. The plugin does not load or contact any of these itself, and does not send them your data. It only detects the ones your own site already uses, so that its cookie notice can gate them.

== Screenshots ==

1. Setup. One button, with no account to open and no API key to paste in.
2. What it knows: everything the assistant has read, and which sources to include.
3. Shop health: what is worth fixing, ranked, with the exact products named.
4. Questions: what shoppers asked, and the ones your shop could not answer.

== Changelog ==

= 1.0.3 =
* The "Powered by Nili" credit is now off by default and appears only if the shop owner turns it on.
* Streamed answers now go through the WordPress HTTP API rather than a direct cURL call.
* Fixed a database error on SQLite (used by WordPress Playground) that stopped the "Asked most often" list from loading.
* Removed PHP notices during indexing when a product had not been indexed before.

= 1.0.2 =
* The report, the unanswered-question worklist, Shop Health and handing a question to a person are now free on every install. They run on your own site, so they should never have depended on a plan, and no longer do.
* The "Powered by Nili" line is now a simple on/off setting under Appearance, on by default and free to turn off.
* Documented the optional OpenAI and Anthropic connections, and clarified that the cookie notice only detects the trackers your own site already uses.

= 1.0.1 =
* Fixed: asking a follow-up with no product in it, such as "are you sure?" or "can you check again?", could make the assistant say it had no details about the product it had just described.
* Fixed: the assistant could reason from something a listing did say to something it did not, for example treating a waterproof rating as an answer about snow. It now says plainly when a listing does not cover what was asked.
* Fixed: "Questions you could not answer" stayed empty even for shops that were being asked about things they do not sell. Those questions now reach the list, where they are worth reading.

= 1.0.0 =
* First public release.
* Answers only from your own products, pages and files, never from the open web.
* Replies in whatever language a shopper writes in, leaving your product names untranslated so they stay findable.
* Photo search: a shopper can send a picture and be shown the closest products you actually stock.
* Shop Health: a ranked list of what is stopping shoppers finding things, with the products named.
* Questions your shop could not answer, recorded so you can see what is missing.
* A built-in cookie notice and consent manager, which holds recognised third-party scripts back until a visitor agrees.
* Signed-in customers can ask about their own orders. Order lookup is scoped by the WordPress session, never by anything the conversation supplies.

= 0.7.0 =
* Reads pages built with Elementor, Divi, Oxygen, Beaver Builder, Breakdance and Bricks. Page builders keep their content outside the field WordPress normally stores it in, so the assistant used to tell shoppers a published policy page did not exist.
* Searches the catalogue on the conditions a shopper actually stated. "Wireless headphones under $80, not Beats" is a description plus a price ceiling plus an exclusion, and the price is now checked against the live product rather than against whatever it was when the store was last read.
* Says so when the answer is not in your store, and offers to pass the question to you by email instead of filling the silence.
* Records every question the assistant could not answer, so you can see what your store is missing.

= 0.6.2 =
* Other plugins' admin notices no longer appear inside Nili's own header, where they looked like Nili complaining.
* The liquid orb now reads as a sphere, lit from above with small clearings moving through it.
* On the Quiet panel the small print sits along the top: who made this on the left, what to expect on the right.

= 0.6.1 =
* Three panel styles and four button styles instead of five and seven. Fewer, and each one a real decision.
* The assistant no longer offers a picture it cannot actually show, and any image that fails to load is removed rather than left as a broken frame.
* Tidier line under the composer, and on the Quiet panel the small print now sits where it belongs.

= 0.6.0 =
* New look. The admin screens now use Nili's own palette and materials rather than borrowed defaults, and the Nili mark appears in the menu, in setup and on the settings header.

= 0.5.5 =
* Typing in the chat no longer triggers keyboard shortcuts on the page around it. Pressing "n" while writing a question could open the WordPress admin bar's notifications panel, because the widget renders in a shadow root and the page could not tell the keystroke came from a text field.

= 0.5.4 =
* The shop health dial now shows your actual score. It was drawing one fixed amount per colour band, so every good score filled the same ring and a perfect 100 never closed.

= 0.5.3 =
* Retired "who can see it". It relied on recognising you on your own shopfront, which stops working behind a cache and fails by showing you an error instead of the assistant. Testing on a single unlinked page does the same job and cannot misfire, and setup now explains how.
* Sites currently set to show the assistant only to their owner keep working exactly as before, and are told what is happening rather than being switched public without asking.

= 0.5.2 =
* Fixed "The assistant is not available" on a shop set to show the assistant only to its owner. Any refusal was being treated as an expired security token, and the recovery discarded the very credential that identified the owner, so the retry could never succeed.

= 0.5.1 =
* Keeps a record of every consent answer, so you can show that someone agreed and to what. No names or addresses, a one-way hash of the IP, the answer and the date. Downloadable as a file, pruned automatically.
* "Check what my site loads" reads your own storefront and reports the trackers actually on it, so you can see what blocking will change before switching it on.
* The notice can be shown only to visitors in Europe and the UK, worked out from their time zone rather than their address.

= 0.5.0 =
* The cookie notice is now a full consent manager. Recognised third-party scripts and embeds are held back until the visitor agrees, rather than merely being asked about after they have already loaded.
* The preferences panel lists every service by name, with what each one stores and for how long, including Nili's own storage, which is declared rather than exempted.
* Blocking is a separate switch from the notice, off by default, so it is turned on deliberately.

= 0.4.6 =
* Fixed a stray tag that closed the settings page early, which put Diagnostics under every tab, hid the Save button, and let the WordPress footer overlap the content.
* "Read them now" is a proper button again; it was using a class that does not exist.
* Shop health says when its report was made by an earlier version, instead of quietly showing advice from checks that have since changed.

= 0.4.5 =
* The cookie preferences panel no longer leaves the page dimmed and unclickable after Save.
* Marketing and analytics start ticked, so visitors opt out rather than in. Filterable for sites serving the EU, where pre-ticked boxes are not valid consent.
* Halo can be dismissed by clicking the page, which it needed, because the skin has no close button by design.
* Halo's bar shows "Talk to Nili" before anything else, and no longer changes width when opened.
* Settings no longer offers a model or AI service to choose; there is nothing to pick.
* A site with no products is no longer told its missing delivery page is costing it sales.

= 0.4.4 =
* Fixed "Could not reach the Nili service" when connecting. The service sleeps when idle and can take longer to wake than the plugin was willing to wait; it now waits long enough and tries twice. Connection errors also say what actually went wrong instead of guessing.

= 0.4.3 =
* Fixed "No AI key has been saved yet." when switching the assistant on. Setup was still asking for a key that 0.4.1 had stopped collecting.

= 0.4.2 =
* Shop health is now a worklist: numbered jobs in the order they are worth doing, five things to start with rather than a wall of names, and one chart showing how much of your catalogue each job covers.

= 0.4.1 =
* Recommended products now appear as a row of cards you can scroll sideways, instead of a column of full-width photographs.
* The cookie notice has a live preview, and the four shapes now actually draw themselves in the chooser.
* Setup no longer asks which AI service to use, because there is nothing to choose. Stores with their own account configure it in wp-config.php.
* The Halo skin always uses the search bar launcher, which is what carries its cycling line of questions.

= 0.4.0 =
* Panel style and button style can now be chosen during setup, beside a live preview of your own shop with the assistant running in it.
* New Privacy tab: a built-in cookie notice in four shapes, with a preferences panel, so you do not need a separate cookie plugin.
* New Help tab: reach us from inside the plugin, with your installation details attached so we do not have to ask.
* Overview now names what has changed since the assistant last read your shop, rather than only counting it.

= 0.3.4 =
* Setup now asks where the assistant should appear before it goes live, so you can try it on a single page, or keep it visible only to yourself, without first putting it in front of every shopper. The last step describes the choice you actually made, and offers to open the page you picked.

= 0.3.3 =
* Fixed "Cookie check failed" on stores behind Cloudflare or a page cache. The assistant no longer depends on the security token printed into cached HTML, and serves a visitor as a guest rather than refusing them when that token cannot be trusted.

= 0.1.0 =
* Initial release.
