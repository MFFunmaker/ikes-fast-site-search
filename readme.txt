=== Ike's Fast Site Search ===
Contributors: isaacborup
Tags: search, relevance, fuzzy search, synonyms, woocommerce search
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Fast site search that handles typos and puts the best matches first. No bloat, no yearly bill, and nothing leaves your site. You're welcome.

== Description ==

WordPress looks through every post for the exact letters that a visitor typed. Posts with them in the title come first, then the newest. This plugin makes an index of your site, like the one at the back of a book, and answers searches from it.

* **The best posts come first.** Each word counts for more in a title than in a text, and for more when few posts have it.
* **Typos are forgiven.** "remingtno" finds "remington", if your site has that word. A line above the results says which word was used: "Showing results for remington".
* **The results show why a post was found.** Each one shows the passage where the words stand, with the words marked in a gray that suits the color of your theme's text. An excerpt that you have written yourself stays, and the words are marked there too. So they are in a theme that shows whole texts.
* **Other forms of a word are found**, in English: "hunting" also finds "hunt".
* **The last word may be unfinished**, so "remi" finds "remington".
* **More is searched:** categories, tags and other public taxonomies, excerpts, authors' names and product codes (SKUs), besides titles and texts.
* **What people read counts, not how it is stored.** The text of synced patterns, of tables made with TablePress and of other blocks and shortcodes is found too. What a block or shortcode keeps from visitors is not.
* **It stays fast on large sites.** With 171,332 posts on a desktop computer, a search for a usual word took about 3 milliseconds and one for a whole question about 32. WordPress itself took more than a second.

It works as soon as it is active. Your theme's search form, results page and filters go on working, because the plugin answers WordPress's own searches. If something is ever wrong with the index, WordPress answers instead.

Everything stays in your own database. The plugin sends nothing anywhere and adds no scripts to your pages. The only style that it adds is a few lines for the marked words, on a page of results that has some.

= Set it your way =

Under Settings > Fast Site Search you choose:

* how much a word counts in the title, the text, each category or tag, the author and so on, or that a place isn't searched at all;
* synonyms, so that whoever types "sofa" finds "couch" too;
* which kinds of content visitors can find;
* what is left out: everything in a category, everything older than some years, or a page with its subpages. Each of these says how many items visitors won't find. A single post, page or product has a checkbox for it where you edit it, also in quick edit and bulk edit;
* which custom fields are searched as well. Each one is listed with what is in it, so you don't have to know its name in the database;
* how the searched words are marked: with a color, a line or just bold, or not at all. You see it on your own page of results, with a warning when it's hard to read;
* which text each result shows: your excerpt, the part of the text with these words, or your theme's usual text.

Next to that you try a search on your own site. It shows the results that visitors would get, why each one is found, and how far it moves up or down. They move along while you drag a slider. Nothing changes for visitors until you save, and until then you can undo each change.

= What stays with WordPress =

Searches in the admin, for media, for a "quoted phrase" and with an -excluded word are still answered by WordPress.

Private posts, drafts and posts with a password are not in the index, so nobody finds them with a search on the site.

Of a post that only members may read, visitors and members find what everybody sees: its title, its categories and tags, and its author. Nobody finds it by a word of its text. The questions below say with which membership plugins this works, and when it doesn't.

= For developers =

These filters change what is indexed. A new index is made after a change, while the old one goes on answering:

* `ikes_fast_site_search_post_types`, `ikes_fast_site_search_taxonomies` and `ikes_fast_site_search_meta_keys`: which are indexed. They have the last word over the settings page.
* `ikes_fast_site_search_stemmer`: how the forms of a word are recognized, for languages other than English. After a change of this one WordPress answers until the new index is ready.
* `ikes_fast_site_search_added_fields`: the fields that your plugin adds, with the name and the usual weight that the settings page shows for them.
* `ikes_fast_site_search_prints`: whether the index has what a block or a shortcode shows, by its name.

These change what is indexed of a post, from the next time that it is read:

* `ikes_fast_site_search_post_ids`: which posts are indexed.
* `ikes_fast_site_search_fields` and `ikes_fast_site_search_batch_fields`: the text of one post or of many, with fields of your own.
* `ikes_fast_site_search_members_only`: which posts only members may read, so that nothing of their text is in the index. When your answer changes, the posts are read again within the hour.

These work at once:

* `ikes_fast_site_search_weights`: what each field is worth.
* `ikes_fast_site_search_synonyms`: what else to look for when a word is typed.
* `ikes_fast_site_search_corrects`: whether typos are corrected.
* `ikes_fast_site_search_notice`: what stands above the results when a typo was corrected.
* `ikes_fast_site_search_shows_passage`: whether a result shows the passage with the searched words, or the excerpt that your theme would show.
* `ikes_fast_site_search_answers`: whether the index answers a search or WordPress does.
* `ikes_fast_site_search_cache_query`: whether the results of a search are kept for a while, on a site with an object cache such as Redis.

`do_action( 'ikes_fast_site_search_reindex', $post_ids )` has posts read again.

`apply_filters( 'ikes_fast_site_search_corrections', array(), $query )` tells which words were corrected in a search that has run.

This makes titles count for more than the settings page says, and finds "trousers" when "pants" is typed (filters are one-directional, so add both directions if you want both):

`add_filter( 'ikes_fast_site_search_weights', fn ( $weights ) => array( 'title' => 8 ) + $weights );
add_filter( 'ikes_fast_site_search_synonyms', function ( $synonyms ) {
	$synonyms['pants'][] = 'trousers';
	return $synonyms;
} );`

With WP-CLI:

* `wp ikes-fast-site-search rebuild` makes a new index.
* `wp ikes-fast-site-search status` shows how the index is doing, and which posts could not be indexed, or only without what their blocks and shortcodes show.

= Who is Ike? =

Ike builds WordPress plugins. He looks grumpy because he has seen what slow, bloated plugins do to good websites. He's actually a nice guy, and he builds the plugins he always wanted to have himself.

* **Fast.** The heavy work runs in the background, so your visitors don't have to wait for it.
* **Secure.** Ike has spent years writing secure PHP software. He checks every release for security holes before it goes out, and if somebody finds one anyway, fixing it comes first.
* **Private.** Ike doesn't want your data. If a plugin has to send something to another service, its page tells you what and why.
* **Complete.** You get all the features. It isn't a trial, and nothing is locked.
* **Easy.** Turn it on and it works. You can change the settings later if you want to.

== Installation ==

1. Install the plugin from the Plugins screen and activate it.
2. The index is made in the background. That takes seconds on a small site and a few minutes on a very large one. Until it is ready, WordPress answers searches as before.
3. Settings > Fast Site Search shows how far it is. There you can also try searches, and change what counts.

The background work runs with WP-Cron, which needs visitors. On a site without any, or with WP-Cron turned off, keep the settings page open until the index is ready, run `wp ikes-fast-site-search rebuild`, or let your server run WP-Cron. It is also needed after you have saved a post with synced patterns, shortcodes or blocks of other plugins: what these show, and the text inside them, is read in the background, a moment later than the rest of the post. With a membership plugin the whole text of a saved post waits for this, because the plugin may not have saved yet who may read it. Its title, terms and author are found at once.

It needs PHP 8.3 or newer with the mbstring extension. It is tested with MySQL 5.7 and 8.0 and with MariaDB 10.11.

== Frequently Asked Questions ==

= How large is the index? =

It depends on your texts, and is about half as large as the table with your posts. 171,332 scientific abstracts take 269 MB there, and their index takes 129 MB. It is kept in tables of its own, whose names begin with your site's prefix and `ikes_fast_site_search_`. While a new index is made, and for up to an hour after that, there are two.

= What happens when I turn it off or delete it? =

When you turn it off, WordPress answers searches again. When you turn it on again, a new index is made, because posts may have changed meanwhile. When you delete the plugin, its tables and everything that you have set are deleted too.

= Which languages does it work with? =

All. Accents may be left out. Words are only reduced to their stems in English, unless you add a stemmer. In languages without spaces between words, such as Japanese and Chinese, characters are looked for.

= Does it work with page caches and object caches? =

Yes. It was tried with Redis, Memcached, LiteSpeed Cache, W3 Total Cache, WP Super Cache, Cache Enabler and Breeze. It is fast without any of them. Where a site has an object cache such as Redis, finished pages of results are kept there for up to an hour, and a change to a post ends that at once.

Most page caches leave pages of search results alone. WP Super Cache keeps them for up to an hour, and some hosts do for about ten minutes, whichever plugin searches. So a new post may show up in a search that late. In WP Super Cache, tick "Search Pages" under Advanced > Accepted Filenames & Rejected URIs, and it is found right away.

= Does it work with a network of sites? =

Yes. Each site has its own index.

= Does it search custom fields? =

Only `_sku` unless you add others under Settings > Fast Site Search, because custom fields often hold things that visitors must not see. A theme or plugin can add them too:

`add_filter( 'ikes_fast_site_search_meta_keys', fn ( $keys ) => array( ...$keys, 'isbn' ) );`

= Can I move or remove the line "Showing results for…"? =

Yes. It appears above the results when a word was misspelled, and looks like any other text of your theme. With a block theme and WordPress 7.0 or newer, open the template for search results in the site editor and put the block "Showing results for…" where you want it. In a classic theme, this line of code does the same, anywhere before the results:

`<?php do_action( 'ikes_fast_site_search_show_notice' ); ?>`

Either way it is shown only once. If your theme or page builder makes its list of results in an unusual way, the line may be missing or stand in a strange place. This helps then too.

This removes it, and typos are still corrected:

`add_filter( 'ikes_fast_site_search_notice', '__return_empty_string' );`

= Why are no words marked in some results? =

Then none of them is in the text that is shown there. The post may have been found by its title, by a category or by a custom field, and then you see the excerpt that your theme always shows. Words in synced patterns, shortcodes and blocks of other plugins are found too, and so are those behind "Read more", but WordPress leaves all of these out of excerpts.

A post with a part that may be hidden from some people, such as a group of blocks for members, shows the excerpt that your theme always shows, too. So does a post whose layout comes from blocks of another plugin, such as the rows of Kadence Blocks, because that plugin may hide each of them. And so does a page made with Elementor that has a widget of another plugin in it, because such a widget may show a template with a part for members.

If you use a membership plugin that this one can't ask, all results show the excerpt of your theme. These plugins are named under "Can a search give away what only members may read?", and the settings page tells you too.

Some themes show the whole text of each result, as WordPress's own Twenty Twenty-Five does. The words are marked there, but not in forms, buttons and code. If your theme shows only titles, nothing changes. Nothing is marked in results that WordPress finds itself, such as those for a "quoted phrase", and in lists that another plugin makes.

A few themes take the results out of WordPress's list themselves and don't use its loop, the one with `the_post()`. Then you see the theme's own excerpts, and nothing is marked. Only the author of the theme can change that.

= Is the text of synced patterns, tables and shortcodes found? =

Yes, in the posts that show it, as somebody reads it who is not logged in. When a synced pattern or a table of TablePress changes, the posts with it are read again. Of what one post shows this way, about the first million characters are found, which is enough for a table with 10,000 rows of eight columns.

When nearly all posts of a very large site show the same pattern, reading them again takes a while: more than 20 minutes for 95,000 posts on a desktop computer. A new index took 2 to 4 minutes there, so "Rebuild index" under Settings > Fast Site Search is faster. Posts that you save meanwhile are found within seconds.

What is not the post's own content is left out: lists of other posts, menus, calendars, comments, forms, carts and accounts. This is decided by the name of the block or shortcode, and developers can decide otherwise with the filter `ikes_fast_site_search_prints`.

Some changes can't be noticed: when a shortcode takes its text from a table of its own or from another website, or when you change the settings of a plugin that hides text. Then press "Rebuild index" under Settings > Fast Site Search. WordPress asks no other website and sends no mail while it reads posts for the index, so a text that comes from another website may be missing.

A plugin may add its shortcodes only while a page is shown. Then the index has the text inside them as it is stored, also what they keep from visitors. WordPress's own search finds that too.

= How do I keep a page out of the search? =

Tick "Leave this out of the search" where you edit it. It is near the date and the status, and in quick edit too. To leave out many at once, choose "Bulk edit" in the list of posts or pages, or make a rule under Settings > Fast Site Search > Content. Both work right away. A rule also counts for what you add later.

Visitors don't find these in any search that WordPress or this plugin answers. Whoever may edit posts still finds them in the admin, and with an app that manages the site. But this only takes them out of the search. Anybody who has the address can still read them, so it's not a way to keep something secret.

= Can a search give away what only members may read? =

Not with these plugins: Members, Ultimate Member, Paid Memberships Pro, Simple Membership, WP-Members, Restrict Content (now Kadence Memberships), Groups, Paid Member Subscriptions, ProfilePress, Content Control from version 2.7.5 on, User Access Manager, Profile Builder, LifterLMS, s2Member, Advanced Access Manager from version 7 on, and the posts that Jetpack and Kit keep for subscribers. The results show no passage of such a post, only what your theme shows anyway. The same goes for a post of which only a part is for members, if that part is a group of blocks, columns or a list, or a part of a page made with Elementor. When you protect a post or open it again, the index follows soon, also when you do that for a whole category. It has to read these posts again first, in the background. For thousands of posts that takes minutes, and until then a search still finds the words of their texts.

WordPress itself answers some searches, such as those with "quotes", and all of them until the first index is ready. With one of these plugins it then only looks at the titles of the posts for members. Of a kind of content that is not in the index nobody has asked which posts are for members, so there it only looks at titles too. Before the first index is ready, that is so for every post.

When your theme or another plugin searches on its own, past this one, it still looks into the whole text, as it does without this plugin. A live search that shows results while somebody types may do that.

If a shortcode or a block keeps only a part of a post for members, the index doesn't have that part. The same goes for a part of a page made with Elementor, Beaver Builder or Page Builder by SiteOrigin that only some people see. But where WordPress itself answers, it finds the words of that part too. Elementor also keeps the text of all parts for excerpts, so the excerpt that your theme shows can have such a part in it, with or without this plugin.

MemberPress, WooCommerce Memberships, Memberful, Restrict User Access, WP Fusion, Patreon WordPress and ContentProtector are not supported, and Restrict Content Pro has not been tried. With these, or with rules of your own, say which posts are for members. This is for all posts in a category:

`add_filter( 'ikes_fast_site_search_members_only', fn ( $members_only, $post_ids ) => array(
	...$members_only,
	...array_filter( $post_ids, fn ( $post_id ) => has_category( 'members', $post_id ) ),
), 10, 2 );`

Without such code, a search finds these posts by the words of their texts. Next to one of these plugins no result shows a passage then, also none of your other posts. Nobody can notice rules of your own, so with those choose "Your theme's usual text" under Settings > Fast Site Search > On your site. Then the results show only what your theme shows anyway.

= A post is not found. Why? =

Settings > Fast Site Search shows whether the index is ready, which posts it could not read, and which ones it has without what their blocks and shortcodes show, and so does `wp ikes-fast-site-search status`. If you try a search there, you also see where its words are found. Look under "What is left out" on the tab "Content" as well: a rule there may be about this post, or somebody has ticked the checkbox for it. A post of a type that is left out of searches, a private post and one with a password are never in the index. One that only members may read is found by its title, but not by its text.

== Screenshots ==

1. The settings page. The results on the right show at once what a change does to your own site.
2. Adding a custom field. The list shows what is in each one, and which are worth searching.
3. The same page on a phone.

== Changelog ==

= 0.1.0 =
* First version.
