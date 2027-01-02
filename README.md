# Ike's Fast Site Search

Fast site search that handles typos and puts the best matches first. No bloat, no yearly bill, and nothing leaves your site. You're welcome.

![The settings page. On the left are sliders for how much a word counts in each place, on the right a search on the same site with its results.](.wordpress-org/screenshot-1.png)

## The problem

WordPress's own search looks for the exact letters somebody typed. Misspell a word and it usually finds nothing. Spell it right and you get the posts with that word in the title, then everything else by date. A post that mentions it once last week comes before an older one that's all about it. And on a large site, each of these searches can take a second.

This plugin makes an index of your site, like the one at the back of a book, and answers searches from that. You keep your theme's search form and results page. Turn it on and it works.

## What you get

- **Typos are fine.** "remingtno" finds "remington", as long as that word is somewhere on your site. A line above the results tells people which word was used: "Showing results for **remington**".
- **People see why a page was found.** Each result shows the part of the text where their words are, with the words marked. The marks suit your theme, light or dark, because their gray depends on the color of your text. If you've written an excerpt yourself, that stays.
- **The best match comes first.** A word counts for more in a title than in the text, and a rare word counts for more than a common one.
- **People don't have to finish the word.** "remi" already finds "remington". In English, "hunting" finds "hunt" too.
- **More of your site is searched.** That includes categories, tags, excerpts, author names and SKUs, plus any custom fields you pick.
- **It reads what your visitors read.** Text in synced patterns, in TablePress tables and in most shortcodes and blocks is found as well.
- **You can add synonyms.** Somebody who types "sofa" finds "couch".
- **You can leave things out.** That can be a category, everything older than two years, a page with all the pages below it, or a single post. Visitors don't find it any more. You still do, in the admin.
- **You decide what counts.** Move a slider and see how the results on your own site change. Your visitors don't see any of it until you save.
- **You choose how words are marked.** That's a color, a line or just bold text, or no marks at all. The settings show it on your own results page and tell you if it's hard to read.
- **It minds its own business.** You don't need an account, it sends nothing anywhere, and the index is in your own database. It adds no scripts to your pages. The only style it adds is a few lines for the marked words, on a page of search results that has some.

If something ever goes wrong with the index, WordPress answers the searches like it did before.

## How fast is it?

These are searches on a site with 171,332 posts, measured on a desktop computer:

| Somebody types | This plugin | WordPress by itself |
|---|---|---|
| A fairly common word | 3 ms | 1,050 ms |
| Two very common words | 13 ms | 1,102 ms |
| Eight words | 32 ms | 1,078 ms |
| A misspelled word | 4.5 ms | 1,043 ms, and it finds nothing |

The slowest search in the tests took 137 ms. Making the index for all of those posts took 38 seconds, and it needs 129 MB. The posts themselves take 269 MB. For a site with 3,633 posts it took 2 seconds and needs 4 MB.

[All the measurements](docs/DESIGN.md#measurements) are in the docs. They also show how good the results are.

## Can it replace the search plugin you have now?

Maybe. It depends on what you use yours for.

**SearchWP.** If you have it for better results, for custom fields and to choose what counts most, this plugin does those things too. Keep SearchWP if you want to search inside PDFs, see what people search for, show results while they type, or have several different searches on one site. This plugin does none of that.

**Relevanssi.** It also puts the best matches first and searches custom fields. Even its free version can do things that this plugin can't: it logs searches, searches comments and looks for "quoted phrases" itself. If you don't need those, try this one, especially if you have a lot of posts or your visitors make a lot of typos.

Both are good plugins, and there's no speed test against them here. Try this one on a copy of your site, with only one search plugin on at a time.

## What it doesn't do

- WordPress still answers searches for a "quoted phrase" or with an -excluded word, and the searches in your admin. Those results look like they did before, without marked words.
- It doesn't search PDFs or comments.
- It marks words in the excerpts or whole texts that your theme shows in the results. It doesn't mark them in titles, or on the page that somebody opens from there.
- It has no search statistics, and no results that show up while somebody types.
- It works in every language, but it only knows the other forms of a word in English.

## If you have posts for members only

Private posts, drafts and posts with a password are never in the index. Of a post that only members may read, the index has the title, the categories and tags, and the author. It doesn't have the text, so nobody can use the search to find out what's in it. The results don't show a part of the text with the words either, just what your theme shows anyway.

**That only works if this plugin knows your membership plugin.** It knows Members, Ultimate Member, Paid Memberships Pro, Simple Membership, WP-Members, Restrict Content (now Kadence Memberships), Groups, Paid Member Subscriptions, ProfilePress, Content Control from version 2.7.5 on, User Access Manager, Profile Builder, LifterLMS, s2Member, Advanced Access Manager from version 7 on, and the posts that Jetpack and Kit keep for subscribers.

It does **not** know MemberPress, WooCommerce Memberships, Memberful, Restrict User Access, WP Fusion, Patreon WordPress or ContentProtector, and nobody has tried it with Restrict Content Pro. With those, anybody could find a members-only post by the words in its text. Either [say which posts are protected](docs/HOOKS.md) with a few lines of code, or don't use this plugin there. Until it knows, no result shows a part of a text with the words, just what your theme shows anyway.

The same goes for posts that you protect with code of your own, but nobody can notice that such code is there. If you don't say which posts these are, choose "The excerpt your theme shows" in the settings. Then the results show what your theme shows anyway, mostly the first lines of a post, and a search still finds the post by the words in its text.

It also works when only a part of a page is for members: a shortcode, a block, or a box on a page made with Elementor, Beaver Builder or Page Builder by SiteOrigin. Nobody finds the page by the words in that part.

There are also a few cases where WordPress itself goes on searching the full text. You'll find them under "Can a search give away what only members may read?" in [readme.txt](readme.txt).

## Install

You need WordPress 6.5 or newer and PHP 8.3 or newer with the mbstring extension. The plugin isn't on WordPress.org yet, so for now you install it by hand:

1. [Download the ZIP](https://github.com/MFFunmaker/ikes-fast-site-search/archive/refs/heads/main.zip) and unzip it.
2. Rename the folder from `ikes-fast-site-search-main` to `ikes-fast-site-search`. The add-ons look for that name.
3. Put the folder in `wp-content/plugins` and activate the plugin in WordPress.
4. Go to Settings > Fast Site Search and try a search.

The index is made in the background while people visit your site. If it's a test site without visitors, keep the settings page open until it's done.

This is version 0.1.0. It's new, so try it on a copy of your site first. WordPress can't update it by itself yet either, so for a newer version you download it again.

If you don't like it, turn it off and you have WordPress's own search back. If you delete it, everything it has saved is deleted too.

## Add-ons

Both are free, and you only need them if you use these plugins:

- [Ike's Fast Site Search for WooCommerce](https://github.com/MFFunmaker/ikes-fast-site-search-for-woocommerce) also searches barcodes, variation SKUs, attributes and reviews, and gets the shop's filters to count the right products.
- [Ike's Fast Site Search for SEO](https://github.com/MFFunmaker/ikes-fast-site-search-for-seo) leaves out the pages that you've hidden from search engines, and searches your keyphrases. It works with Yoast SEO, Rank Math, All in One SEO, SEOPress and The SEO Framework.

## For developers

- [HOOKS.md](docs/HOOKS.md) has the filters and actions, with examples.
- [DEVELOPING.md](docs/DEVELOPING.md) tells how to run the tests and where things are in the code.
- [DESIGN.md](docs/DESIGN.md) explains how the index and the ranking work.

## Questions and bugs

[Open an issue](https://github.com/MFFunmaker/ikes-fast-site-search/issues). It helps to know what you typed, what you expected to find, and your versions of WordPress and PHP.

## Who is Ike?

Ike builds WordPress plugins. He looks grumpy because he has seen what slow, bloated plugins do to good websites. He's actually a nice guy, and he builds the plugins he always wanted to have himself.

## License

[GPL 2.0 or later](LICENSE), like WordPress.

SearchWP, Relevanssi and the other plugins named here belong to their owners. This plugin isn't connected to them or endorsed by them.
