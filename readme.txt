=== Nili for WooCommerce: AI Shopping Assistant, Chatbot & Product Finder ===
Contributors: niliagent
Tags: woocommerce, chatbot, shopping assistant, product search, customer support
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free AI shopping assistant for WooCommerce: 50 answers a month free, no API key. Answers from your own products and finds items by photo.

== Description ==

Nili is a free AI shopping assistant for WooCommerce. The free plan includes 50 answers a month and every feature, with no API key, no AI account and no credit card. It reads your products and pages, then answers shoppers from them, with real links, images and prices, and says so when the answer is not in your store.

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

= Will it recommend products that are out of stock? =

It knows the stock state of every product it read and will say when something is unavailable. Re-read your store, or leave the automatic daily check on, to keep that current.

= What happens if the AI service is down? =

The visitor sees a short, plain error rather than a broken widget, and nothing is charged.

= Does it store my visitors' conversations? =

Conversations are held for 30 minutes so the assistant can follow a thread, then discarded. Thumbs-up and thumbs-down ratings are kept so you can see what is working. Visitor IP addresses are never stored, only a salted, one-way hash used for rate limiting. When you turn on return and exchange requests, each request is emailed to you with the order number, the items, the reason, what the shopper would like and a link to the order, with the billing email on the order as the reply address. Nili never changes the order. If you switch on back in stock emails, a shopper's email address is kept on your own site only after they agree to it, used for one email you approve, and deleted 30 days after sending or 90 days after the request, whichever comes first.

= My site uses a page cache or a CDN. Will the widget break? =

No, including on Cloudflare. Caching is the normal case for a busy store, so the widget is built for it: it never relies on the security token printed into the page, because cached HTML serves the same token to every visitor until the cache entry expires. Instead it fetches a fresh one at runtime from a URL a cache cannot answer from a stored copy, and if that token is refused it retries as an ordinary guest rather than showing an error.

Product questions therefore work on a fully cached page. The one thing that needs a real signed-in session is a shopper asking about their own order, which is by design. Order details are never served to a request WordPress has not authenticated.

= I use Cloudflare. Is there anything to set? =

Nothing required. Two settings are worth knowing about:

* If you have a page rule that caches everything, purge the cache once after installing or updating, so visitors get the current widget rather than a stored copy of the previous one.
* Rocket Loader changes when scripts run. The widget is built to tolerate it, but if the assistant does not appear, switching Rocket Loader off for the page is the quickest way to confirm whether it is involved.

= I use LiteSpeed Cache or another caching plugin. Is there anything to set? =

Nili clears the page cache of LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, SiteGround Optimizer, WP Fastest Cache, Breeze, Autoptimize, Hummingbird, WP-Optimize and Nginx Helper whenever you save its settings, so a new colour or corner reaches shoppers straight away.

If LiteSpeed Cache's Guest Mode, JS Combine or delayed JavaScript is switched on, the chat button may only appear after a visitor first scrolls or taps. To show it straight away, go to LiteSpeed Cache, then Page Optimization, then Tuning, and add `nili-ai-shopping-assistant` to the JS Excludes and JS Deferred/Delayed Excludes lists. If your host also runs a CDN, such as the Hostinger CDN or Cloudflare, purge it after changing how Nili looks.

= I build with Elementor and my site's styling broke right after installing. Is it Nili? =

Almost certainly not, and the same thing happens when you install, update or remove any other plugin. Some Elementor sites that use custom breakpoints keep a set of generated stylesheets in their uploads folder, and Elementor deletes that whole folder whenever a plugin is added, updated or removed. It rebuilds most of it on the next page view, but not those custom-breakpoint files, so icons and headers can suddenly render enormous. Installing Nili is simply what happened to trigger it that time.

The quickest fix is in Elementor itself: go to Elementor, then Tools, then Regenerate Files and Data. Your styling returns immediately. If it keeps recurring after every plugin change, the surer fix is to have Elementor rebuild those files automatically, or to reset your custom breakpoints to the defaults if you did not set them on purpose.

One thing worth knowing if the site looks fine to you but broken to a visitor, or the reverse: a CDN can keep serving the old stylesheet for a while, so test with the cache cleared. There is a full write-up, including how to confirm it in one command, in docs/elementor-css-conflict.md in the plugin download.

= I activated Nili and my site started redirecting in a loop. Did Nili break it? =

Almost certainly not. Nili has no redirect of its own. This is a site-address problem that activating the plugin only made visible, and it shows up most often on brand-new hosting, where the site is already live on your real domain but WordPress still has the temporary domain your host gave you set as its address. Nili's live preview loads whatever address WordPress reports for itself, so it loads that temporary domain, which redirects to itself and shows "redirected you too many times".

Fix it once. In Settings, then General, set both "WordPress Address (URL)" and "Site Address (URL)" to your real domain, with https. If your host puts the site behind a proxy or a CDN, which Hostinger and Cloudflare both do, also add these to `wp-config.php`, above the line that says "stop editing":

`define( 'WP_HOME', 'https://yourdomain.com' );`
`define( 'WP_SITEURL', 'https://yourdomain.com' );`
`if ( isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) && false !== strpos( $_SERVER['HTTP_X_FORWARDED_PROTO'], 'https' ) ) { $_SERVER['HTTPS'] = 'on'; }`

Then clear every cache, your caching plugin and your CDN, and reload. To confirm it was never Nili, deactivate it and open the temporary domain directly: it still loops, because the loop comes from the address setting, not the plugin.

== External services ==

Nili sends data to one external service by default, Nili Cloud, operated by Sama Nova LLC at https://api.nili.chat. Nothing works without it. If you instead define NILI_PROVIDER and NILI_API_KEY in wp-config.php, the same data goes to the provider you chose (OpenAI, Anthropic or Azure OpenAI) under your own account and their terms, and Nili Cloud is not contacted.

**When it is contacted**

* Once, when you press "Switch it on" during setup, to register this site and receive its connection.
* Each time the assistant answers a shopper, to generate that answer.
* Each time your store is read or re-read, to turn your text into the form the assistant searches.
* When you send a message from the Help tab inside the plugin.

**What is sent**

* On registration: your site URL and site name.
* On each answer: the shopper's question, the last few turns of that conversation, the handful of your own records the site has already matched to it, an uploaded photo if the shopper attached one for that single request, and, when a signed-in customer asks about their own order, that order's status, items and total.
* When you turn on order checks: for an order the shopper is allowed to see, its number, status, date, item names and quantities, total, tracking number if one was recorded and, when you turn on answers about a purchase, how many days ago it was placed and completed. These are sent to Nili Cloud to answer the question. The order number and email a shopper types are part of their message, like any question. The order's addresses, phone number, payment details and notes are never sent.
* On indexing: the text of the products, pages and files you chose to include.
* On a support message: what you typed, your reply address, and, only if you leave the box ticked, details about this installation such as WordPress and PHP versions.

**What is never sent**

Shopper IP addresses are converted to a one-way salted hash before they leave your site. Conversation history is held on your own server and discarded after 30 minutes. Your catalogue is stored on your own server, not ours.

Answers are generated by an enterprise AI provider under contract to Sama Nova LLC, in the United States. Your data is never used to train any model, and that is a term of the contract rather than a policy. The current provider is named in our privacy policy, linked below.

Terms of service: https://nili.chat/terms/
Privacy policy: https://nili.chat/privacy/

**A note on the cookie notice**

The built-in consent manager recognises common third-party scripts, such as Google Analytics, Google Tag Manager and the Meta (Facebook) pixel, so it can hold them back until a visitor agrees. The plugin does not load or contact any of these itself, and does not send them your data. It only detects the ones your own site already uses, so that its cookie notice can gate them.

== Screenshots ==

1. Setup. One button, with no account to open and no API key to paste in.
2. What it knows: everything the assistant has read, and which sources to include.
3. Shop health: what is worth fixing, ranked, with the exact products named.
4. Questions: what shoppers asked, and the ones your shop could not answer.
5. Answers: each product Nili recommends appears once as a card, with its photo, a short reason, the price and whether it is in stock.
6. Add to basket: one press on a card, and the shop's own basket updates straight away.
7. Search by photo: a shopper sends a picture and gets the closest products in your shop.
8. Latest questions: the newest ones shoppers asked, with email addresses and order numbers shown as dots.

== Changelog ==

= 1.5.0 =
* New on Home: What your shoppers want this week. See what shoppers asked most, what they asked for that you do not sell or that was sold out, and how many questions Nili could not answer, with a button to see them. The Monday email opens with the same summary.
* New on Home: how many pages Nili appeared on this week and how many times shoppers opened it. These are anonymous daily totals kept on your own site for 90 days.
* Questions shoppers asked, on your product pages: when you answer a question that was asked on a product page, you can show the question and your answer on that product, in its own tab. Move answers to any product, or take them off, from Your answers.
* New switch in Abilities: Help AI assistants recommend your products. Adds the brand, barcode, sizes, colours and your answered questions to the product details that Google, ChatGPT and other assistants read. It never replaces what WooCommerce or your SEO plugin already provides. Starts off.
* New switch in Abilities: Help your search box. When your shop search finds nothing, or a shopper types a whole sentence, Nili shows the products that match what they meant. It only shows products it is confident about. Starts off.
* Apply this fix, in SEO improvements: when shoppers ask something a page does not answer, Nili drafts the answer from your store for you to check, then adds it to that product or page when you press Save. WordPress keeps the previous version of the page, so it can be undone.
* Clearer tabs in Nili's screens, with an icon on each, the open tab highlighted, a count where something needs you, and the tabs stay in view as you scroll.
* Ask about your store can now tell you what shoppers asked for but could not buy.

= 1.4.1 =
* Faster shop pages: Nili's chat button and window now download about half as much, and Nili does less work on every page. Animated chat buttons rest after a few seconds and wake when a shopper points at them, and the chat window is only built when a shopper reaches for it.
* On phones, the round chat button now sits a little in from the screen edge so it is always fully visible.
* A new look for Nili's screens in WordPress, with this week's numbers at the top and what needs you first, in light and dark.
* Set-up is now four steps: Switch it on, Read my store, Try it, Go live. Try it shows what Nili could not find in your store and questions to test it with, written from your own products.
* Questions you ask while testing Nili, in set-up, on your own shop or in Ask about your store, no longer use up your monthly answers.
* A short reminder on the Dashboard and Plugins screens if set-up is not finished, which you can put off for a week.
* An optional box, when you deactivate Nili, to tell us why. Nothing is sent unless you choose a reason and press Send.
* Tested with WordPress 7.2.

= 1.4.0 =
* New name: Nili for WooCommerce: AI Shopping Assistant, Chatbot & Product Finder. The plugin's address and your settings stay the same.
* New answer layout: when Nili recommends products, each one appears once as a small card in the order Nili recommends it, with its photo, name, a short reason it fits, the current price and whether it is in stock. No more repeated links or large photos at the end of an answer.
* With "Add products to the basket" switched on, product cards get an Add to basket button. Products with sizes or colours get Choose options, which opens the product page. The shop's own basket updates straight away.
* New on Home: when shoppers keep asking for something Nili could do with one more switch, Home suggests that switch with your own numbers, for example how many shoppers asked where their order is this week. The button opens the switch for you to turn on. Nili never turns anything on by itself. Choose Not now, or Do not suggest this.
* New on Home: a plain line at the top says when Nili is not working and the one thing to do about it. It covers a lost connection, answers that keep failing, a paused store, a month's answers used up, coming soon mode, Nili hidden from shoppers, pages or products not read, and a quiet chat. The serious ones also come in the daily alert email.
* New on Home: Recent sales after a chat shows what a shopper asked about and what they then bought. It names products only, never the shopper.
* New: one email the first time a shopper buys after talking to Nili. The weekly email now includes recent sales after a chat.
* New under Questions: Latest questions lists the 20 newest questions, answered or not. The two week chart now counts by your shop's own day.
* The question lists under Questions hide email addresses, order numbers and phone numbers that shoppers typed.
* New under Settings, then Privacy: Keep a record of what shoppers asked. Choose Off, 30 days, 90 days or 1 year. Choosing Off removes what was already kept as soon as you save.
* Nili now knows your delivery costs from your WooCommerce shipping settings, including free delivery over an amount and collecting in person.
* Nili now reads the products you set to go well together, and suggests them when a shopper asks what goes with something.
* Shoppers can ask for products under, over or between prices, and Nili names matching products with their prices.
* A shopper can give the order number and email in one message to check an order.
* Nili never offers to cancel or change an order. With return requests or Pass to a person switched on, it passes the request to you by email and leaves the order as it is.
* Back in stock: after you approve the emails, Nili says how many were sent, and Home lists the recent sends.
* The daily limit message is friendlier, gives your shop's contact details and no longer looks like an error.
* The chat no longer contacts your site on every page view, only when a shopper reaches for it, so your pages load faster.
* The review request now shows only on Nili's own screen.
* Fixed: the answers counter on Home could stay at 0 for a while. It now catches up within a minute.
* Fixed: your own test questions, asked while signed in as the store owner, no longer use up the daily limit. Failed order checks no longer count toward it either.
* Fixed: a store that lost its connection now opens on Home with a Reconnect button, instead of the first step of setup.
* Fixed: a photo search no longer counts as two answers, and a paused store is no longer told its answers are used up.
* Fixed: shopper ratings could be refused once the day's limit was reached. They are now saved, and the chat says thanks only when the rating was saved.
* Fixed: a back in stock request could save an email address given for someone else. Nili now saves only the shopper's own address, after asking and hearing yes.
* Fixed: a follow up such as "does it come in black?" now stays on the product Nili just named.
* Fixed: an answer could repeat one from another conversation, and new products could be missed after Nili read your shop again.
* Fixed: Draft an answer could come back empty, and questions about a long policy page could miss part of it.
* Fixed: a greeting or suggested questions saved during setup could be lost.
* Fixed: My own number for the daily limit now starts at your plan's number.
* Fixed: products with options but no main price were described as not available to buy online. Grouped products and products sold on another website are described correctly too.
* Fixed: "Where is my last order?" could stop at "I can check that" with no answer, and Nili could carry over an order number that belongs to someone else.
* Fixed: a product name could show twice at the end of an answer when its picture came from another website.
* Fixed: lists that start in the middle of a sentence now show as lists, and short code words and links inside them show clearly.
* Fixed: on phones, the chat button stays above every bar fixed to the bottom of the screen, and long questions no longer push the Questions tab sideways.
* Fixed: a question that was only a photo shows in your list as a photo, not a blank row.
* Easier by keyboard: the chat opens on its consent button, closing it returns you to the chat button, rating an answer keeps your place, and every new button on Home and in the chat shows clearly where you are.
* Safer: a rating is tied to the answer it rates, a yes to back in stock emails covers only the address that was asked about, and problems caused by a shopper's own request, such as a photo that cannot be read, are no longer counted as Nili failing.
* Fairer: each plan has a daily share of free photo readings, so one busy store cannot slow photo search for others.
* Clearer setup: "Every page" is marked as recommended, and the tips point to the right place in Settings.

= 1.3.3 =
* Fixed: on WordPress 6.0 the store check on the SEO improvements tab could stop with an error.
* Fixed: on servers without PHP's multibyte text extension, the discount code filter and the hiding of personal details in shopper questions now work.

= 1.3.2 =
* Clearer Nili screens. The tabs are now Home, Questions, Abilities, Knowledge base, SEO improvements, Appearance and Settings. Questions holds Questions and Shopper feedback, and the smaller tabs under a main tab are easier to see.
* Photo search has its own switch at the top of the new Appearance tab.
* On a paid plan, the plan card shows your plan, how many answers you have used and your licence key with most of it hidden. An Upgrade plan button shows the bigger plans.
* The weekly email card now says which address it goes to and that your own site sends it.
* Fixed: on phones, the chat button could sit on top of a bar fixed to the bottom of the screen, such as the Storefront theme's bar with the basket button, so shoppers tapped the chat instead of the basket. The chat button now moves up above any such bar, and back down when the bar goes away.

= 1.3.1 =
* Fixed: on some stores Nili read the products but none of the pages, so it could not answer from the shipping, returns or size guide pages. This happened when the first published pages were Shop, Cart, Checkout and My account. After you update, Nili reads your pages at its next check for changes, with nothing for you to do.

= 1.3.0 =
* New name: Nili, AI Chatbot, AI Photo Search & Product Finder.
* A new Home screen shows what Nili answered, what it did for shoppers, and what is waiting for you. Six tabs replace the old layout.
* New "What Nili can do" screen. Every new ability has its own switch and starts off, including on stores that already run Nili. Nili never offers an ability you have not switched on.
* Basket: shoppers can say "add the medium in blue" and the right size and colour goes in the basket. The basket count on the page updates and Nili offers a checkout link.
* Order checks for signed-in customers, and for guests with their order number and billing email. Guest checks are rate limited and show only status, date, items, total and tracking.
* Answers about a purchase, such as warranty and returns, from the order and your own policy pages.
* Return requests: Nili collects the details and emails them to you. It never changes an order.
* Suggestions from the upsells and cross-sells you already set in WooCommerce, at most one per answer, and never again once a shopper says no.
* Compare two or three products side by side, and a guided finder that asks a few questions before suggesting.
* Back in stock: shoppers who ask for it, or say yes when Nili offers, and write their own email get one email when the product returns.
* Nili can take up to three steps for one question, such as find, then add to basket, and it still counts as one answer.
* Activity list: every basket add, order check, suggestion and request Nili handled, kept for 30 days.
* Approval inbox: anything waiting for your yes, in one place.
* Answer it once: write the answer to a question Nili could not answer, or let Nili draft it for you to edit, and Nili uses it from then on.
* Alerts: a short notice and an optional daily email when many shoppers ask something Nili cannot answer, when discount codes are failing, when the chat goes quiet, or when your month's answers run low.
* Ask Nili about your store: questions about the last 30 days, answered from your own figures.
* The Monday email now shows the week's answers, what Nili did, anything waiting and your store score. It no longer quotes shoppers.
* Nili now knows which size and colour combinations are sold out, and re-reads a product soon after its stock changes.
* Page and post text keeps its line breaks and lists, so long policy pages are read correctly.
* The per-visitor limit now works behind Cloudflare and local proxies without extra setup.
* Plan descriptions now say plainly that every feature is on every plan. Paid plans add answers a month.

= 1.2.0 =
* New SEO improvements tab. Nili scores every page and product on your own server, with no keyword to type, and gives you a short list of what to do first.
* See which questions your shop cannot answer yet, grouped together and matched to the page that should answer them.
* New reports on what shoppers ask: topics, languages, and the products they ask about, with an optional Monday email.
* Sales after a chat now work: paid orders placed after a conversation are counted once, and removed if the order is cancelled or refunded. Shoppers who refuse analytics are left out.
* The cookie notice is rebuilt. Shoppers can change their choice at any time, turn services on and off, and use it fully by keyboard.
* Trackers can wait for consent without breaking videos: held videos and maps show a load button, and Google still sees your video details. New installs hold trackers by default.
* Added support for browser privacy signals, a Do Not Sell or Share link for US visitors, and a cookie table for your policy page.
* Cookie records now include a consent ID, keep no order keys in page addresses, and export in full.
* Nili now works with WordPress's Export and Erase Personal Data tools, and offers suggested text for your privacy policy.
* A clear agreement to the Terms and Privacy Policy is now part of setup.
* Customers who cancel a paid plan keep it until the period they paid for ends.
* The discount filter now covers more languages.
* A calmer, simpler look across the Nili screens.
* Fixed: a question could not be unticked in the Questions tab.

= 1.1.7 =
* The conversation now stays on screen when a shopper refreshes or changes page. It is kept in that browser tab only, and cleared when the tab closes, when they press Start over, or when they log out.
* When you publish, edit or delete a page or product, Nili now re-reads it about a minute later, so answers stay current without waiting for the daily refresh.
* Correct answers are no longer counted as questions Nili could not answer, in any language. Your report shows real gaps, and the offer to pass a question to you appears only when it is needed.
* Follow-up questions such as "What sizes?" now keep the product being discussed, and a new question in the same chat finds its own products.
* Fixed: correct answers could lose a line when a product link held an accented or non-Latin letter, such as Chinese or Arabic.
* Fixed: product details such as "100% merino wool, 190gsm" could be removed by mistake.
* Shop Health now recognises shipping, returns and other policy pages written in other languages.
* Text from page builders such as Elementor no longer runs together, which helps Nili find it.
* The plan shown in your Nili screen now updates by itself after you upgrade.
* The list of what Nili stores in the browser, shown to shoppers in the cookie notice, is now complete.

= 1.1.6 =
* Shoppers now see Nili in their own language. Everything a shopper reads, from the chat button and messages to the cookie notice, now comes in Arabic, Chinese, Dutch, French, German, Italian, Japanese, Polish, Portuguese (Brazil), Russian, Spanish and Turkish, following your site language.
* When the assistant is busy or has used its answers for the month, shoppers get a clear message in their language instead of a technical one.
* Adding to the basket from the chat now reliably finds the right product, and is no longer offered on shops that do not sell online. Internal action text can no longer appear in an answer.
* When the right product depends on something the shopper has not said, such as how many people it is for, Nili now recommends the likely options and asks one short question.
* Messages that try to trick the assistant no longer fill your list of questions it could not answer.
* Adding to the basket from the chat now works on every shop that sells online. Before, it could fail without saying why.
* A smaller chat window: more compact on computers, and on phones a floating card that leaves your page visible around it instead of covering most of the screen.
* Easier to read in every style. The shopper's own messages always have readable text whatever your accent colour, Glass stays light over dark pages, Quiet's text no longer mixes with the page behind it, and placeholder text is darker.
* Everyday words in an answer are no longer linked to a page of the same name, such as About.

= 1.1.5 =
* Nili now finds the right product more often, especially when shoppers write in another language. Your store switches over by itself at its next scheduled refresh, and a notice on the Nili screen lets you switch straight away with Read everything again.
* The daily refresh now re-reads only what changed. Before, it could read every product again each night.
* Messages that try to trick the assistant now get a polite reply about what it can help with, instead of an error.

= 1.1.4 =
* Products the assistant mentions are now always linked and shown as picture cards under the answer. Pages it refers to, such as a shipping or returns policy, are linked too.
* A warning when another chat or WhatsApp button, such as Tawk.to, Tidio or Joinchat, may sit in the same corner as Nili, with how to move it.
* Saving settings now clears LiteSpeed Cache, WP Rocket and other popular page caches, so changes reach shoppers straight away. The chat connection is never cached by LiteSpeed.
* The cookie notice now sits above the chat button, which moves up out of its way while the notice shows. Preference switches start unticked, the notice sends Google Consent Mode v2 signals, works with the WP Consent API, and recognises 31 services including reCAPTCHA, Stripe, PayPal and popular live chats.
* The daily limit can now follow your plan automatically.
* Answers taken from FAQ and policy pages are no longer counted as unanswered.
* Uninstalling now also removes the private "Try Nili" test page.
* "Sizing and fit" in Shop Health is now "Sizes and dimensions", and the privacy step before the first question is explained in setup and Settings.

= 1.1.3 =
* Setup has a new step, "Where it appears", with a one-click private test page so you can try Nili yourself before any shopper sees it. You can switch it to your whole site later under Appearance.
* The Quiet style no longer has a panel: the conversation floats over your page above a slim typing bar, older lines soften as new ones arrive, product photos show as a carousel, and a click anywhere closes it.
* A new Liquid button that takes on your accent colour, a refreshed Nili orb, and a cleaner Talk to Nili button.
* Choose the questions the Talk to Nili and search bar buttons show, so they fit service and information sites as well as shops. With none set they simply say "Ask me anything".
* After 20 good answers to real shoppers, a small note asks if you would leave a review. Dismiss it once and it never returns.
* The assistant no longer appears on a "Page not found" screen when a private page is chosen as a test page.
* The translation template no longer carries stray strings.

= 1.1.2 =
* Security update, recommended for every store. Answers that contain unusual link and image formatting can no longer slip markup past the display code (found in our October audit; no store was affected).
* The assistant only shows images hosted on your own site, and the request that refreshes the chat connection now only works from your own pages.
* Invented discount codes are caught in far more phrasings, and are held back while the answer is still streaming rather than removed afterwards.
* Old conversation and consent records are now cleared on their own daily schedule, even when automatic re-reading is switched off.
* Credentials moved out of the autoloaded settings into their own option, and uninstall now removes every option, user note and schedule the plugin created.
* Hidden products and custom fields are no longer read into the assistant unless you opt in with the nili_index_custom_fields filter; password-protected pages are always skipped.
* Smaller hardening: a cap on handoff emails, a tighter check on service addresses, a safer cookie blocker on very large pages, and a limit on how much a PDF can expand while being read.

= 1.1.1 =
* Security update, recommended for every store. Reconnecting a store to the Nili service now proves the request really comes from that store before anything is handed over. Update before you next reconnect.
* The assistant will no longer mention a discount code unless it exists as a real, unexpired coupon in your store.
* The service address field in settings now only accepts secure, public addresses.
* A calmer, more compact site check. It now only appears for a problem that is happening right now, each note can be hidden for a week or for good with "Don't show again", and it disappears by itself once the problem is fixed. Advance warnings move to Tools, then Site Health.

= 1.1.0 =
* The assistant now fits mobile screens properly. When the keyboard opens, the conversation stays in view and the message box sits just above the keyboard instead of hiding behind it.
* A refreshed launcher button with a lighter, modern look that adapts to light and dark storefronts.
* New optional greeting: the assistant can gently offer help after a visitor has spent a little time on a page. It is off by default and can be switched on in the settings.
* Stronger protection against misuse: a daily limit per visitor, so one person cannot use up the day's answers for everyone.
* The assistant now reports simple events (opened, asked, answered, enquiry sent) to your website analytics, so you can measure it in Google Analytics or Tag Manager.

= 1.0.7 =
* After Nili has answered a good number of questions on your store, it now shows a gentle, dismissible note inviting you to leave a review. It appears once and never nags.

= 1.0.6 =
* The Site check notice can now be dismissed once you have read it. It stays hidden per user and comes back on its own only if a new problem appears.
* The dashboard now shows which version of Nili you are running.
* Small reliability fixes.

= 1.0.5 =
* Added a Site check that looks at the site around Nili and flags only what can actually break it, such as an Elementor custom-breakpoint stylesheet that other plugins delete, or a WordPress Address that does not match how the site is served. It is advisory and never changes another plugin. The same checks appear under Tools then Site Health.
* The "Talk to Nili" launcher now types more general example questions, so it reads well on service and information sites, not only shops.
* Tidied the setup and help text.

= 1.0.4 =
* The live preview no longer covers the assistant with the cookie notice, so the button and panel styles are visible while you choose them. The notice still previews on its own in the cookie settings.
* Added two colours for the cookie notice, Light and Glass, alongside the default Dark. The colour is separate from where the notice sits.
* Two launcher buttons were redrawn: "Talk to Nili" types a real question after a glowing caret, and the orb now shows the Nili mark under a bead of liquid glass.

= 1.0.3 =
* First public release.
* Answers only from your own products, pages and files, never from the open web.
* Replies in whatever language a shopper writes in, leaving your product names untranslated so they stay findable.
* Photo search: a shopper can send a picture and be shown the closest products you actually stock.
* Shop Health: a ranked list of what is stopping shoppers finding things, with the products named.
* Questions your shop could not answer, recorded so you can see what is missing.
* A built-in cookie notice and consent manager, which holds recognised third-party scripts back until a visitor agrees.
* Signed-in customers can ask about their own orders. Order lookup is scoped by the WordPress session, never by anything the conversation supplies.
