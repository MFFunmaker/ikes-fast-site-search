# Ike's Fast Site Search: design

`Language`, `Indexing`, `Searching` and `Administration` are built. `Insights` (statistics) is not.

## Goal

The fastest and most relevant search that a WordPress site can run in its own database, without an outside service. Both
are claims to prove, so every number here is measured, and the rules for ranking are the ones that measured best.
`bin/benchmark` repeats the measurements on any computer.

Out of scope: search forms, results templates, Office files, telemetry. PDF files are planned.

## Measurements

Relevance was measured on 2026-12-28 and speed on 2026-12-31, with WordPress 7.2, PHP 8.5 and MariaDB 10.11 with 128 MB of memory,
on a desktop computer.

### Relevance

nDCG@10 [1] over searches whose right answers people have judged: 1 is a perfect order, 0 finds nothing. The collections are
from BEIR [1], with the same searches for each column.

| Collection | Posts | Searches | WordPress | `FULLTEXT` of MariaDB | This plugin |
|---|---|---|---|---|---|
| nfcorpus, food and health | 3,633 | 250 | .174 | .273 | **.317** |
| scifact, scientific claims | 5,183 | 250 | .008 | .541 | **.696** |
| fiqa, questions about money | 57,638 | 250 | .005 | .092 | **.272** |
| trec-covid, scientific abstracts | 171,332 | 50 | .424 | .309 | **.617** |

WordPress asks for every word, so whole sentences rarely find anything. That is why it does so badly on scifact and fiqa.

These collections have titles and texts only, in English. They say nothing about how much categories or custom fields should
count, or about other languages. Other search plugins have not been measured.

### Speed

Each time is for a whole `WP_Query` of ten results without any cache, on the 171,332 posts of trec-covid:

| | Median, ms | Slowest, ms | WordPress, median, ms |
|---|---|---|---|
| A rare word | 1.6 | 2.5 | 934 |
| A word in 900 to 3,400 posts | 2.7 | 5.6 | 1,050 |
| One of the 20 most common words | 11 | 21 | 889 |
| Two of them | 13 | 17 | 1,102 |
| A common and a rare word | 8.5 | 13 | 1,062 |
| Eight words | 32 | 49 | 1,078 |
| The first two letters of a word | 33 | 78 | 288 |
| A misspelled word | 4.5 | 7.5 | 1,043 (finds nothing) |
| Three words that nobody has | 1.8 | 1.8 | 810 |
| A common word, in one category | 19 | 36 | 244 |
| A common word, in one year | 19 | 35 | 304 |
| A common word, newest first | 47 | 58 | 855 |
| A common word, page 50 | 12 | 26 | 892 |
| The 20 most common words together | 133 | 137 | 1,041 |

The last row is the slowest search found. None of these took more than 20 MB of memory, or more than 1 MB on a site with 3,633
posts.

An index of them takes about 38 seconds and 129 MB, where the posts themselves take 269. For 3,633 posts it is 2 seconds and 4 MB.

## Bounded contexts

| Context | Its job | Its language |
|---|---|---|
| `Language` | Turns text into terms, the same way for posts and for searches | Word, term, stem, tokenizer, analysis |
| `Indexing` | Keeps an index equal to what the site's visitors may read | Document, field, corpus, blueprint, generation, stage, change, failure |
| `Searching` | Ranks posts for what somebody typed | Phrase, clause, reading, closeness, engine, weight, requirement, eligibility, correction, ranking, passage, mark |
| `Administration` | Lets an owner set the search and see what that does | Setting, status, preview, in the words of WordPress: categories, pages, products |
| `Insights` (later) | Shows owners what visitors look for and don't find | Search record |

How they relate, from upstream to downstream:

| Upstream | Downstream | Relationship |
|---|---|---|
| WordPress | `Indexing` | Anticorruption layer. `Infrastructure` turns posts, terms and custom fields into documents, and what the site has registered into a corpus. |
| `Language` | `Indexing`, `Searching` | Shared kernel. Both must cut words and budget typo edits (`Typos`) in exactly the same way, or nothing is found. It is small and pure, and each index remembers which analysis it was made with. |
| `Indexing` | `Searching` | Customer and supplier, through published contracts: `Indexing\Application\Contracts\IndexReader` and `Field` (names such as `title` and `meta:_sku`). How the index is stored is not part of it. |
| WordPress | `Searching` | Conformist. A search is whatever `WP_Query` says it is, and its conditions are taken as they are written. |
| `Indexing`, `Searching` | `Administration` | Customer and supplier, through four contracts: `IndexManagement`, `SearchTuning`, `LeftOut` and `ResultMarks`. `Administration\Domain` holds only the rules for classifying and warning about custom fields (`CustomField`, `ValueKind`). |
| `Searching` | `Insights` | Published events, once `Insights` exists. |

`Searching` has ports of its own, `Dictionary`, `Occurrences` and `Eligibility`. Their adapters translate the contract into
its own words: an indexed term becomes a `KnownTerm`, and an occurrence gets a meaning. `Shared` holds the database
connection, the lock, and the notes about work that can end PHP. It has no rules, and Domain and Application may not use it.

`Indexing` and `Searching` are separate because they change for different reasons and mean different things by the same word:
to one a term is something that a document holds, to the other something that a visitor may have meant.

### Where the rules are

- **`IndexState` is the one aggregate.** It decides which generation of the index answers searches, when a new one is needed,
  and whether that one may take over. It is loaded and saved as a whole, through `IndexStates`.
- **The index is a projection of the posts.** It can be thrown away and made again, so it is not an aggregate and doesn't
  pretend to be one.
- **`Interpreter`, `Requirement`, `Relevance` and `Spelling`** hold the rules of `Searching`. Ranking is plain PHP that needs no
  database, so it is tested by itself.
- **`Corpus`** says what is indexed. Reading posts and deciding whether the index can answer a search both go by it. Its
  `influences` are what other plugins do to the text of posts, by name and version, and which blocks and shortcodes are printed.
  So when one is turned on, changed or turned off, the index is made again without anybody asking for it.
- **`Tuning` and `Selection`** are what an owner has set: the first belongs to `Searching` and works at once, the second to
  `Indexing` and needs a new index. Both keep only what differs from the defaults, so better defaults and post types that
  come later reach every site. Each `Rule` for what visitors don't find is part of the first.
- Domain and Application are pure PHP. `tests/ArchitectureTest.php` reads every file and fails when a layer or a context uses
  what it must not, even through an import, a callable or a function's name as text.

### Another database

The index is behind the ports of `Indexing` (`Storage`, `Index`, `Draft`) and its contract, so one in PostgreSQL would be another
set of adapters. That is not all: `Searching\Infrastructure` reads conditions that WordPress wrote for MySQL, and WordPress
itself needs a translation layer to run on PostgreSQL. Nothing of this is built.

## The index

Each index is a *generation* with its own tables, `wp_ikes_fast_site_search_<number>_…`:

| Table | Primary key | Holds |
|---|---|---|
| `terms` | `first` | All terms, about a hundred in a row: how many posts have each, which terms have it as their stem, and where it occurs if that is in few places |
| `postings` | `term_id, first_post` | Where each of the other terms occurs: blocks of post IDs, fields, counts and lengths, packed |
| `words` | `length, first` | All words that a misspelled one can mean, by their length, and the site's most common words |
| `posts` | `post_id` | What the index has of each post, so that it can be taken out again, and whether only members may read it |
| `fields`, `kinds` | `id` | Names of fields, and of post types with statuses, with totals |
| `changes` | `post_id` | Posts that changed and wait, and those that failed with the reason |
| `drafts` | `slice, source, part` | What a new index has read and not sorted yet |

**Why packed blocks.** With a row for each occurrence, a search for a common word reads hundreds of thousands of rows. Blocks
that PHP scores were 10 to 25 times as fast as the best SQL statement found, with the same ten results.

**Why they are not compressed.** A block has only the steps from one post to the next, nearly always in one byte, and what many
postings have in common it has once (`PostingBlock`). That makes a full one a third as large as plain numbers. zlib made it an
eighth smaller still, but then it took twice as long to unpack, and a search for common words unpacks hundreds. Each block ends
with a checksum, so that a row which was cut off or changed doesn't quietly lose its posts.

**Why neighbours share a row.** Of 342,000 terms, 327,000 are in so few places that their postings fit in 512 bytes, and most are
in one post. With a row for each, what the database adds to every row and its copies of the term in three more indexes took 61 MB.
About a hundred terms that follow each other in the alphabet, with their postings, are one row of two kilobytes after zlib
(`TermPage`), and all of them are 8 MB. So these parts of the index are only ever expanded while somebody uses them. For a search
that is one row for each word, which takes .03 ms. A post that is saved writes a hundred of them again, so a new one takes 54 ms
instead of 25, after the answer to the browser.

**Why a post has numbers for its words.** `posts` is only read when a post changes, and had as many bytes as the postings. Now
the 8,192 most common words of the site have numbers (`CommonWords`), and only the others are spelled out. They are chosen when an
index is made and stay as they are until the next one.

**Weights are not in the index.** They belong to the engine, so changing one works at once.

### Making a new index

An index is made to a *blueprint*: post types, statuses, taxonomies, custom fields, language, stemmer and layout. When the site
wants another one, a new generation is made while the old one goes on answering. After an update that changes the layout or the way
in which texts are cut into words, this version can't read the old one, and WordPress answers until the new one is ready:

1. **Read** all posts, and write their terms to `drafts` in the order they come.
2. **Sort** them, one slice of the alphabet at a time, and write every posting once, in the order of its key.
3. **Catch up** with the posts that changed meanwhile.
4. **Take over**, unless more than 1 % of the posts failed. A search may still be reading the old tables, so they go with the next
   hourly check.

Writing each post straight into the final tables would touch pages all over the index. With an index nine times as large as
the database's memory, 48,536 posts were not done after 500 seconds that way. This way takes 54.

It can be interrupted at any point, and goes on from there. What it reads is saved every few seconds, so it also gets ready on a
server that kills PHP after a while. A process that is killed can't ask for the next one, so then the hourly check goes on.
To get that far less often, a process works for at most half of the time that PHP has. WP-Cron runs the events of all plugins in
one request, so there the time counts from when that began, and each of ours does at least one step.

Of the posts that wait for the index in use, each process does at most 250 before it goes on with the new one, which will have
all of these changes anyway. When 67,000 of 100,000 posts waited and all of them came first, nothing had been read for the new
index after six minutes. Now it is ready after two.

### Keeping up

A post that is saved is indexed right after the response is sent. Many at once wait in `changes`, which WP-Cron and WP-CLI
work through. So does a post with blocks or shortcodes that have to be printed, and on a site with a membership plugin the text of
every post.

- **An edit during indexing is not lost.** Each change has a revision, and only the revision that was read is ticked off. That comes
  right after the transaction in which the index changes. MariaDB 11.6 and later end a transaction that comes upon a row which
  somebody else has changed since it began.
- **What somebody saved last is indexed first.** Its revision is the time. So nobody waits until an import has been read. Posts
  that only show something that has changed, such as a synced pattern or the name of a category, have low ones and come after all
  others. On a site with 100,000 posts, of which 90,000 waited because of one pattern, new posts were found within five seconds.
- **A post is replaced completely or not at all**, in one transaction. If the connection breaks at a moment that leaves this
  in doubt, the index is made again.
- **One process at a time** writes. It holds a lease that it keeps renewing, so a process that dies blocks others for two
  minutes at most, and one that comes back too late notices that another has taken over.
- **A post that fails holds up nothing.** It is set aside with the reason, which `wp ikes-fast-site-search status` shows, and is
  tried again within the hour.
- **Changes behind WordPress's back** (imports, SQL) are found by comparing all posts with the index once a day: which ones there
  are, their type, their status and when they were changed. Another text with the same date isn't noticed. Then
  `do_action( 'ikes_fast_site_search_reindex', $post_ids )` helps.
- **A damaged index is replaced.** When a row can't be read, WordPress answers that search, and a new index is made in the
  background, at most once a day. If that doesn't help, the disk or the database has a fault that no index can mend.
- **No number of an index is given twice.** A new one gets a number above those of all tables that are there, whoever made them.
  Otherwise two processes that begin at once, or one that comes back late, would write into the tables of another.
- **A clock that was ahead holds up nothing.** After it is set right, a lease, an event or a note that would last for hours or years
  counts as expired.
- **A change of many long posts is written in portions,** each in a transaction of its own. Otherwise taking 50 posts with very
  many words out again needed more memory than PHP may have. A single post is always one transaction, in which 5,000 words are
  written at a time.
- **Saving a custom field asks for nothing new.** WooCommerce saves each one of a product in the way that can also give it another
  name, and WordPress doesn't tell the old one. So the names of all that a post has are read once, and not one for each field.
- **If the tables are gone**, for example because the site was copied without them, WordPress answers until they are back.

### What blocks and shortcodes show

The index has the words that somebody who isn't logged in reads in the post's own content. Nearly always they are stored in the
post, and only the tags have to go (`PostText`). But of a synced pattern or a table of TablePress the post has only the number,
and what a shortcode or a setting of a block hides is stored like any other text. A post with one of these is *printed*: WordPress
makes its blocks and shortcodes as for the page, without what the theme and other plugins add to every post (`PostPrinter`).

- **Only WP-Cron and WP-CLI print posts, for nobody in particular.** Whoever saves a post is logged in and sees more, and in the
  admin many plugins have no shortcodes at all. So after a save the index has at first what everybody surely sees (`ShownText`),
  without what stands inside other plugins' blocks and shortcodes or in their settings, because these may hide it. The rest follows
  in the background. What is entered into a block of Advanced Custom Fields is only known from what the block shows.
  Whoever starts WP-Cron doesn't matter either, or the index of an owner in the office would have what only the office sees. So
  the request is made that of somebody who opens the post's page, without cookies, a session, a referrer or an address of their
  own. Plugins can still ask PHP for what the request really had, with `filter_input()` or `getenv()`, or have done so before. So
  the settings page starts WP-Cron without cookies, and where the requests of visitors do its work (`ALTERNATE_WP_CRON`), those
  with cookies print nothing. Only the address of the computer that has the settings page open can still be seen like that.
- **The name decides what is printed** (`PrintedNames`). Of the blocks of WordPress and WooCommerce these are only synced patterns,
  patterns of themes, footnotes and playlists, because all other text of the post is stored in it. Of the others it is all that have
  no word in their name that tells of something else, such as "posts", "login" or "cart". Text between two tags belongs to the post
  whatever the name is. What turns out to go through other posts is left out, because the index has these on their own.
  `ikes_fast_site_search_prints` has the last word. A post is also printed when the editor has hidden one of its blocks, or bound one to
  a custom field.
- **Only sites with a plugin that can hide any block pay for it.** Block Visibility, Members and others do it with WordPress's
  filters for blocks. If somebody uses these who isn't known to be harmless, all posts with blocks are printed.
- **Each post is printed in a world of its own.** This runs other people's code, made for a page that is shown once. The hooks,
  the query, the user, the language, the time zone, output, headers and how PHP reads letters and handles errors are as before
  afterwards. When a block or shortcode fails, only its own text is missing. Sending a mail, asking another server, going to
  another page and `wp_die()` fail there, if it is done with WordPress's functions, so nothing of that happens.
- **Visitors get nothing of what is made there,** because it lacks what belongs to other posts, and forms and buttons. TablePress,
  Smart Slider and others keep what they have made and show it to everybody for a day. That way a slider was without its titles,
  and a table without its "Add to cart". So a shortcode can read the database but not change it. It can also read from a cache
  that lasts longer than a request, but puts nothing there (`ForgetfulCache`). What it writes into files or with a connection of
  its own does stay, and what it puts into a cache whose object isn't in `$wp_object_cache`, where WordPress has its own. So does
  what a function in the database changes when a statement that only reads calls it.
- **No styles are made there.** Four of WordPress's filters for blocks only do that. With them a new index took more than twice as
  long on a site with a block theme, and WordPress kept the styles of every post in memory, 11 KB for each.
- **What ends PHP can't do it for ever.** Nobody can catch `exit`, a full memory or the end of the time, which is 20 seconds of
  computing for a post. But the process that dies can still say which post it was printing. That post is read as it is stored
  until somebody saves it or changes a plugin or the theme, and `wp ikes-fast-site-search status` and the settings page name it. A name
  that has ended PHP in three posts is printed in none, or a site with it in all posts would need as many processes. When a plugin
  or the theme changes, all posts with this name are read again. An event sees to that. The request that changes plugins may be
  the one that updates this one, so it has the old classes, and any that it asks for now would come from the new files. When the
  process of that event is killed, the next one has to know which names these were, so they are in the event for it.
- **A process that is killed from outside can't say anything,** and one that has printed a post may still end while it cuts the text
  into words. So `RiskyWork` notes the posts before they are printed and until their words are read, up to 20 together, in a row
  of the options table that WordPress never loads. Who finds that note prints each of these posts with a note of its own. If that
  process ends too, it was the post in the note. With such notes from the start one process less would die. But on the disk of a
  desktop computer MySQL 8 with its defaults took 8 ms to write one, and a post with a synced pattern is printed in 2 to 3. And on
  a server that ends every process after a while, nearly each time an innocent post would get the blame.
- **Of a post the first million bytes of text are read, and the first 50,000 different words.** That is enough for a table of
  TablePress with 10,000 rows of eight columns, which takes 2 seconds. To take the words of such a post out again and write as many
  others takes 48 MB. Where a post prints more, what everybody surely sees of its stored text comes first.
- **A post with more than 200 KB is only read in the background, with a note of its own,** whatever is in it. If that ends PHP, and
  there is nothing to print in it or it ends PHP once more without that, the index has only its title, its terms and its author.
  So no post can keep the others from being read. A new index reads these posts last, because until then it has the words of many
  posts in memory. Nobody reads more than ten million letters of a post, which is a text with pictures inside of it.
- **Another event is planned before the work starts,** and taken away after it. Some servers kill a process without a word, and then
  that event goes on after two and a half minutes, when the lock of the killed process has expired.
- **WP-Cron stops before the memory is full.** Many plugins leave a bit behind for each post that they show, up to 5 KB with those
  that were tried. When two thirds of what PHP may use are in use, another process goes on. Otherwise a post would get the blame
  that only came last. WP-CLI has no such limit.
- **A new index takes no more memory than there is.** Reading stops to save when it has taken 48 MB, or 40 percent of what PHP may
  still use if that is less. For 500 posts of 3,000 words each 32 MB are enough that way. With 48 MB in any case it took 95, and where a
  server lets PHP have no more than that, each process died at the same post and the site never got its index. But it never stops
  for less than 4 MB. Otherwise a process with hardly any memory left would save each post on its own, and the slices of the
  alphabet would be cut by the words of a single post.
- **A slice of the alphabet that is too large is cut again.** The first posts decide where it is cut, and when the others are in
  another alphabet, nearly all of their words can be in one slice. Before it is sorted it is cut by a sample of its own words, and
  so are its pieces as long as one is more than one and a half times as large as it should be.
- **WP-Cron gets no more than a visitor.** Content Control hides nothing from it. So while a post is printed `wp_doing_cron()` says
  no, and Content Control, which looks at the constant instead, is asked to decide again.
- **An address of WP-Cron with more in it than usual changes no names.** Some plugins leave shortcodes out when something is in the
  address, and anybody can call `wp-cron.php` with that. Each time the whole index would be made anew. WordPress and the usual ways
  to start WP-Cron on a server write nothing there but `doing_wp_cron`. Where an address has more, such as a key, the index notices
  new shortcodes when WP-CLI or the settings page does the work.
- **WP-Cron and WP-CLI may know different names,** because some plugins do less in one of them. Each compares with what it knew
  itself. Otherwise they would make the index anew by turns.
- **When a synced pattern or a table changes, the posts with it are read again.** An event looks for them in the texts of all posts,
  also through other patterns. With 5,000 posts and 54 MB of text that takes half a second for a pattern and two seconds for a
  table. When ten wait already, as after an import, all posts with any pattern or table are read again instead. Reading them takes
  longer, about 60 posts a second, because all words of a post are written again. On a site with one pattern in 95,000 posts it
  took more than 20 minutes, where a new index took two.
- **The same when a saved template of Elementor changes.** A page that shows one has its number in the layout, so the event looks for
  the number there, also through other templates. It is careful: a page with the same number for something else is read again too.
  With 5,000 layouts of 30 KB that takes 1.7 seconds.

Nobody notices when something else changes what a post shows: an option or a table that a shortcode reads, the hour until which a
block is visible, the settings of a plugin that hides blocks, or its next version. The same goes for a template that a page shows
by anything else than its number, such as the menus and the content that Royal Addons and ElementsKit keep for a widget, and for a synced
pattern in a layout of Beaver Builder. Then `do_action( 'ikes_fast_site_search_reindex', $post_ids )` helps, or a new index.

What a plugin does only when a page is shown, on `template_redirect` for example, the background doesn't know. Shortcodes that are
added there stay text, with their names, and with what they would hide.

What it costs, measured on 2026-12-30 with 5,000 posts of 11 KB and 40 blocks each, or 17 KB and 58 blocks with the block theme.
These are medians. For a new index it is processor time, because other programs were running:

| | Without all this | As it is |
|---|---|---|
| A new index, nothing to print | 4.7 s | 4.8 s |
| A new index, each post shows a synced pattern | 4.6 s | 14 s |
| A new index with Members, Block Visibility, WooCommerce and Yoast SEO, so that all posts are printed | 4.8 s | 15 s |
| A new index with a block theme and a plugin that can hide blocks, so that all posts are printed | 6.6 s | 16 s |
| An editor saves a post, the whole request | 97 ms | 98 ms |
| A visitor searches for a word in one of 50 tables of TablePress, the whole request | 371 ms, by WordPress | 25 ms |

### Pages of a page builder

Elementor, Beaver Builder and Page Builder by SiteOrigin keep the text of all parts of a page in its content, for searches, feeds and
excerpts. Who may see a part is decided when the builder prints it, often by another plugin, and the content doesn't say so. It has
what each widget showed to whoever saved the page, and that is mostly somebody who may see everything. So the index has the builder
print such a page for nobody in particular, and keeps those lines of the content that are in there (`PageBuilders`). The page shows
more, such as menus and lists of other posts, and that is not its own text.

- **This is done only for pages where a part may be hidden.** Hiding goes through a few hooks of each builder, so these tell who can do
  it. Of fifteen plugins it is known what stands in a layout when they hide something. Some others only change how a part looks. Any
  other plugin or theme that listens there may hide something on every page, so then all pages of this builder are printed.
- **A page with a widget that isn't known is printed too.** The builders' own widgets are known: they show the same to everybody, or
  the content has them as they were typed. A widget of another plugin may show a saved template with a part for members, or a text for
  those who are logged in, and no hook tells. The same goes for a shortcode in an accordion, in tabs or in a toggle of Elementor, and
  for any shortcode in a layout of SiteOrigin's builder. So a new widget of a builder costs a little time until it is named here, and
  gives nothing away.
- **What can't be printed stays out.** In the admin nobody can print for visitors, so after a save the index has the title until the
  background has read the page, and when the builder fails it stays that way.
- **Who can hide parts is one of the corpus's influences.** When such a plugin is turned on or off all posts are read again, and a process
  in which it does nothing still knows that it is there.
- **Elementor makes excerpts from the content too,** with all its parts. `IndexingModule::with_hidden_parts_among()` says of which
  pages that may show something hidden, and these get no passage in the results. Beaver Builder prints the layout for an excerpt, as
  whoever looks at it may see it. The one by SiteOrigin makes its own from the first two rows.
- **Elementor needs a key to print for the first time.** It prints many widgets as a shortcode with a key first, and then only
  those with the right key. It makes that key with the first page that it ever shows to somebody. On a site where that hasn't happened
  yet the index couldn't save one, and each of these widgets would be empty. So it gives Elementor one while it prints.
- **Without a page builder this costs nothing.** With one, the layouts of the posts are read, five at a time.

Printing a small page takes Elementor 4 ms, Beaver Builder 1.3 and SiteOrigin's builder .3. To read the layouts of ten posts and look
through them takes 1 ms with 30 KB each, 3 ms with 220 KB and 13 ms with a megabyte. Twelve of the fifteen were tried on 2027-01-02, as
a visitor sees the pages. Elementor Pro has to be bought, and what LifterLMS and TranslatePress write was only read in their code. On
the same day 235 kinds of widgets were put on a page each, those of Elementor and of four plugins that add more, and all of these
pages were found by their text. A part that is shown at some hours or days only is read as it is at that moment.

### Posts that only members may read

Membership plugins show everybody the title of such a post, and a message instead of its text. So the index has only its title,
its terms and its author (`Field::is_open()`), and no result, count or correction can give away a word of the text.

- **The membership plugin decides.** For each of the seventeen that are supported there is a small class in `Membership/`. It asks
  the plugin itself, always for a visitor who isn't logged in and without a page, whoever saves the post and wherever. Some
  plugins answer differently on the page of a category or an author. Asking often takes several queries for a post. So where the
  plugin's data allows it, one query first finds the posts that can have a rule at all.
- **If nobody can say who may read a post, its text stays out.** That can happen when a plugin has a fault.
- **A page of results asks once more,** before it shows [passages of the texts](#the-passage-with-the-words-in-each-result).
- **The text of a saved post comes with the background work.** Many membership plugins save their rule in a request of its own, after
  the post, and some say in the admin that nothing is protected. Until then the index has what everybody sees of the post, and
  WordPress, where it has to answer, looks at no more than that.
- **WordPress's filter `post_password_required` counts too.** Some plugins ask for more than a password with it.
- **In WordPress's recovery mode the index waits.** There WordPress leaves out a plugin that fails, and that may be the one that
  keeps posts for members. Nothing stops somebody who leaves it out with WP-CLI's `--skip-plugins`. What is read then has the
  text in it until the next hourly check.
- **Such a post never fails.** The index keeps what it has of any other post that can't be read, but here that could be the text
  from before. So if a filter of another plugin fails at it, the index takes the title, the terms and the author as WordPress
  has them. If it is the filter that says which posts may be found at all, the index takes nothing.
- **The index follows the rules.** One rule can be about a whole category, and most of these plugins tell nobody when it changes.
  But all of them write it to the database, and `RuleWatcher` notices that. It also notices when a category or a page is put
  below another one, whose rules it may get. Then all posts are asked about again in the background. The index knows what the
  answer was before, so only posts with another answer are read again. The same happens every hour, and when a plugin is turned
  on or off.
- **WordPress can lose the event for that.** It keeps all events in one list, and after each one WP-Cron writes the list as it was
  when that process began. So while a slow event of another plugin runs, new ones get lost. An option says that posts are still
  to be compared (`Worker::UNCOMPARED_OPTION`). It is loaded with all others, and a minute later the next page that somebody opens
  asks for the event again. Tried with Members and an event of four seconds: before, the text was found until the hourly check.
- **Why it is not one of the corpus's `influences`:** then a whole new index would be made, and until that is ready the old one
  would go on answering with the text.
- **A rule for very many posts takes a while.** Each post is found by its old text until it is read again. That takes about 10 ms
  for a post on a site with 3,000 of them, and 34 on one with 100,000. There a rule for 9,150 posts took five and a half minutes
  of work, and a whole new index takes one. Asking for a new one doesn't help yet, because the old one is brought up to date
  first.
- **WordPress sees only their titles** when it has to answer a search or to make the feed of a search's comments, except in the
  admin for those who may edit posts. Being in the admin is not enough: anybody can call its addresses, and other plugins may
  search there before WordPress asks who it is. In its SQL the content and the excerpt of these posts count as empty, also in the
  order of the results and in whatever another plugin has made of the conditions. Otherwise a search that excludes a word would
  tell whether such a post has it. That was tried with WP Extended Search 2.3.0 and with Better Search 4.7.1, which uses a full
  text index.
- **It gets the list of these posts from the index.** A post that `ikes_fast_site_search_post_ids` leaves out has an entry there too,
  without any words and with another mark. So WordPress knows which ones these are and doesn't find them at all.
- **Where nobody has asked who may read a post, WordPress sees only its title too.** That is so for all posts while there is no
  index, and for a type of posts that isn't indexed, when a query names it: `?post_type=topic&s=…`. WordPress's REST search names
  all types. This only counts on a site where something can say that a post is for members: one of the seventeen plugins, the filter
  `ikes_fast_site_search_members_only` or `post_password_required`. On all others WordPress looks into the whole text, as it does
  without this plugin.
- **A search without filters is out of reach.** `get_posts()` turns them off unless it is told not to, and some live searches use
  it. Then WordPress looks into the whole text too.

Asking about 3,000 posts takes this long, measured on 2026-12-30. The whole index of such a site takes about 2.5 seconds, and the
hourly comparison up to 0.2 seconds longer than asking. Without any of these plugins nothing is asked, and the index takes as long
as before. On a site with 100,000 posts, of which Restrict Content keeps 20,000 for members, asking takes 12 seconds, a whole
index 54 and the hourly comparison 23.

| Plugin | Version | Posts for members | Median of 5, ms |
|---|---|---|---|
| WP-Members | 3.5.8.5 | 300 | 73 |
| Groups | 4.11.0 | 300 | 86 |
| Members | 3.3.8 | 300 | 87 |
| Ultimate Member | 2.14.4 | 600 | 86 |
| Paid Member Subscriptions | 3.1.8 | 600 | 100 |
| User Access Manager | 2.3.23 | 600 | 204 |
| Simple Membership | 4.9.5 | 600 | 259 |
| ProfilePress | 4.18.3 | 600 | 268 |
| Content Control | 2.7.6 | 600 | 278 |
| Restrict Content, now Kadence Memberships | 4.0.8 | 600 | 451 |
| Paid Memberships Pro | 3.2.2 | 600 | 495 |

And these on 2027-01-02, on a computer that had other work too:

| Plugin | Version | Posts for members | Median of 5, ms |
|---|---|---|---|
| Kit | 3.5.8 | 600 | 88 |
| LifterLMS | 11.1.6 | 600 | 111 |
| Jetpack | 16.5.3 | 600 | 127 |
| Profile Builder | 4.1.1 | 600 | 159 |
| Advanced Access Manager | 8.0.2 | 601, one of them by its address | 313 |
| s2Member | 261223 | 600 | 372 |

With LifterLMS the text of a course or membership that has a sales page is out of the index, because its page shows visitors the sales
page instead. Of the plugins that can't be asked, Restrict User Access, WP Fusion, Patreon WordPress and ContentProtector were tried too.

Advanced Access Manager can also close an address. It is asked about the address of each post, and that takes a third of its time. Its
versions before 7 and those of Content Control before 2.7.5 can't be asked in this way, so they count as plugins that nobody can ask.

These are the versions that were tried. Restrict Content Pro was not, and MemberPress is not supported. A site with these can name
its posts with the filter `ikes_fast_site_search_members_only`.

## A search, step by step

1. Cut the search into words, with `Language`. At most 20 count.
2. Look up which terms of the site each word may mean: the word itself, other forms of it, synonyms, and for the last word
   those that begin with it. A term that is less near is worth less.
3. For a word that the site doesn't have, look for terms that are spelled alike. If there are none, it is ignored. A word that is
   only in posts that this search can't find counts as one that the site doesn't have. Otherwise the results for the other words
   would tell that there is such a post.
4. Rank the posts that have every word. If they are fewer than 30, rank those that have any. The very common words that
   WordPress lists for each language are never required.
5. Leave out what the rest of the `WP_Query` doesn't want: categories, dates, authors, custom fields.
6. Check the posts of the page against the query once more, because one may have been hidden a moment ago, and hand them to
   `WP_Query`.

### What `WP_Query` decides and what the index does

Everything in a query except the text keeps its meaning, whoever wrote it. Post type and status are in the index. The other
conditions are asked, as WordPress wrote them, about the posts that were found. Up to 1,000 posts are looked up by ID. For
more, one query brings all matching posts as a bitmap: 2.2 MB for 171,332 posts, where a list took up to 120.

A condition that a joined table decides, such as a category, is answered without the posts table. That table holds the texts,
and reading many of its rows is by far the slowest part of a search. The time for the condition alone, for 171,332 posts:

| | With the posts table | As it is |
|---|---|---|
| One of five categories | 1,140 ms | 6 ms |
| Not in a category | 485 ms | 53 ms |
| One year | 405 ms | 19 ms |
| One author | 440 ms | 26 ms |
| A price | 830 ms | 38 ms |

**Another order than the best first.** For a list by date the newest posts of all are looked at first, because most searches find
ten of them there. When they don't, or for another order, the database sorts the posts that were found. It gets them as a list in
JSON, which takes 2 ms for 1,100 posts and up to 92 for 60,000 (`PostOrder`). Together with a hint against the primary key, the same
statement took minutes. So a test reads the database's plan.

**A list of posts isn't sent to the database again.** A filter of a shop can put thousands of products into `post__in`, and some hosts
throw a statement away that is longer than 16 KB. So PHP compares what was found with such a list, and also puts it in the order of
the list when the query wants that. The statement for the page names only the posts of that page.

### What a search doesn't have to read

- **A word that says little about a post is only looked up for posts that can win with it.** The most common words of a search
  bring in no posts of their own. So the posts are ranked without them first, and then they count only for those that they can
  still bring among the best.
- **Blocks without one of the wanted posts are passed over.** Each block ends where the next one begins, so that is known before
  it is unpacked. For 16 posts or fewer only the blocks are read in which they would be.
- **Very long lists are ranked in parts.** When the words of a search occur more than 120,000 times, one part of the posts comes
  after the other, and only the best of each are kept. The search with the longest lists takes 20 MB of memory that way, and 41 at
  once.
- **The parts of a score are added up in the same order everywhere.** Another order can change the last digit, and equally good
  posts would change places from one page to the next. One search then showed 440 different posts instead of 620.
- **Results are kept for up to an hour** in WordPress's object cache, until something changes that can be found. An order in a
  shop, a draft or a revision doesn't count. Only searches that also look at categories, at other posts or at the number of
  comments start anew then too, because WordPress says that the terms have changed whenever anybody saves a post or comments on
  one. A change that is made while this plugin isn't loaded, as with `wp --skip-plugins`, ends all that was kept: WordPress marks
  every change of a post, and this is a mark that the plugin hasn't seen. The posts of a kept page are checked against the query
  each time, like those of a new one. On most sites this cache lasts only for one page. With Redis or Memcached it lasts longer.
- **Nobody has to tell an object cache that the index has changed.** A process may not reach it: PHP on the command line often has
  no extension for Redis, some cache plugins do nothing in the admin, and PHP can end right after it has saved something. So each
  index has a random number in the database, in the table with the fields, that is another one after every change and is written
  in the same transaction. A search reads it first, together with the fields and the kinds of posts, and a kept page counts only
  with the same number. The state of the index itself is an option, and WordPress may have an old one in its cache. A search that
  meets an index that is gone asks the database, and so does everybody who writes to the index.
- **A post that was saved is taken out of an object cache twice.** WordPress does it while it saves the post. But each query puts its
  posts back at its end, so one that began a moment before brings the old title back, and it stays until the next change. So the
  plugin does it once more at the end of the request. With 170 searches a second for a post that is saved again and again, 2 % of the
  edits left an old title in Redis before, and 0 to .5 % do now. With WordPress alone it is .6 to 1.8 %.
- **Words and postings are not kept in an object cache.** With Redis, a search was not quicker when they were there (2.8 ms and 2.6
  for a rare word, 4.0 and 4.2 for a usual one), and the first search for a word took twice as long, because it had to put them
  there. InnoDB has them in memory as well.
- **Visitors can't fill an object cache.** They can ask for any year, author or category, and the list of all posts of one of
  these can be large. So there are 16 places for such lists, each with one bit for every post, and a new one takes the place of an
  old one.
  A search with conditions on other tables, such as the prices of a shop, or in an order that comes from one, is not kept,
  because nobody says when these change. `ikes_fast_site_search_cache_query` has the last word.

### What the owner leaves out

An owner can leave out everything in a category or another term, what is older than some years, a page with its subpages, and
single posts. Visitors don't find these in any search. Whoever may edit posts still finds them in the admin.

- **The index knows nothing of it.** Each search asks the site which posts these are (`PostsLeftOut`) and takes them out of what it
  has found. Taking them out of the index was the other way, and reading a post again takes 10 to 34 ms. Half of 171,332 posts
  would have taken most of an hour, and visitors would have found them until then.
- **So nothing has to follow.** A rule works when it is saved, for any number of posts. A post becomes two years old without
  anybody saving it. A category can get another name or parent, or a page be put below another one, and the next search goes by
  that. Nothing in the background has to notice.
- **The settings page shows a rule before it is saved,** and also what comes back without one, because the index still has the words.
- **It is the same where WordPress answers.** Its own statement gets these conditions too, and the posts that
  `ikes_fast_site_search_post_ids` leaves out. Before, a quoted phrase, an -excluded word or the feed of a search found those.
- **Who searches for nothing doesn't see it either.** Then WordPress shows everything on its page of results. A list that only hands
  over what was typed is no search as long as that is nothing, so it stays as it is, such as the posts of the REST API.
- **A plugin can want all of its posts.** With `ikes_fast_site_search_answers` it has WordPress answer, as the add-on for WooCommerce
  does for apps that manage a shop, and for blocks with products that an owner has chosen by a keyword. Then the posts that plugins
  leave out of the index are found. What the owner has left out still isn't, except by who may edit posts and asks with an app.
- **An app that manages the site finds everything,** as the admin does, for one word and for a phrase alike. WordPress answers it. It is
  known by naming no page that it asks from. Browsers name one, so on a page of the site everybody finds the same. Only where a
  site tells browsers to name no page, who works on it also finds there what is left out, in results while somebody types.
- **A rule about a category that was deleted leaves nothing out,** and its line on the settings page says that it is gone.
- **Single posts have a custom field,** `_ikes_fast_site_search_left_out`. So it goes where the post goes, in an export too, and
  there is no list to keep. Asking for all of them takes .1 ms.
- **Each site of a network has its own,** and deleting the plugin deletes the rules and the custom fields.

What it costs, as the median of `benchmark/speed.php` in milliseconds, each version three times in turn on the 171,332 posts of
trec-covid (2027-01-01). Without a rule a search asks only for the single posts:

| | Before | Without a rule | A category with a fifth of all posts | Two rules about half of them |
|---|---|---|---|---|
| A rare word | 1.3 | 1.4 | 1.8 | 2.1 |
| A word in 900 to 3,400 posts | 2.2 | 2.1 | 9.9 | 34 |
| One of the 20 most common words | 8.2 | 8.1 | 17 | 44 |
| Eight words | 31 | 29 | 44 | 102 |
| A misspelled word | 2.5 | 2.7 | 11 | 36 |
| A common word, newest first | 42 | 44 | 53 | 80 |

That is the time to get the list of all these posts, a bit for each, when more than 1,000 were found. With Redis or Memcached it
is kept until a post or a category changes. Saving rules takes 20 ms, and counting what one leaves out 1 to 110.

On a site of a usual size there is little to pay: with 3,633 posts, a rule about almost half of them adds about 1 ms to a search.

It can't help in these cases:

- To WordPress, a block that lists posts by a keyword is a search as well. So what is left out is missing there, though the editor
  shows it.
- While there is no index, nobody can tell which posts `ikes_fast_site_search_post_ids` leaves out. Rules and single posts are left out
  then too.
- `get_posts()` turns all filters off unless it is told not to, so a live search that uses it finds everything.
- WooCommerce's Store API looks through names and SKUs by itself, without a search of WordPress. So it finds everything, unless the
  add-on for WooCommerce answers it.
- Some hosts throw long statements away. If a rule is about a category with thousands of others below it, WordPress's own statement
  would get too long there, and goes without the rules. Then a quoted phrase finds these posts. The index still leaves them out.

### Pages of WPGraphQL

WPGraphQL doesn't ask for the second page, but for the posts after a certain one, the cursor. It writes that into the SQL as a
condition: posts that are older. That is right for a list by date, but the best posts come in another order, so some were never
shown and others twice. `GraphQLPage` takes this condition out again, and the page is cut from the ranking right after the
cursor's post. When the query asks for another order, or when WordPress answers the search, the condition stays.

If the cursor's post was deleted, nobody can tell where the page is. Then it is empty, and says that there are no more, whoever
answers. WPGraphQL would start again from the first post, and never come to an end. The same goes for a place in the ranking when
that post was changed, so that the search doesn't find it any more.

Of a post that only members may read, WPGraphQL only gets to see the title when it works out a page.

A later page takes hardly longer than the first one. With 18,075 posts found among 24,000, the search takes 6.2 ms for the first
page, 7.6 for page 50 and 7.5 for the last one (median of 15). WordPress takes 56 to 60.

### What differs from WordPress

`tests/WordPress/SameAsWordPressTest.php` runs the same searches both ways. For whole words that are spelled right the
results are the same posts, except:

- When few posts have all the words, posts with only some of them follow. WordPress shows only the first kind.
- WordPress finds "art" in "start". This plugin finds the beginnings of words, and only for the last word.
- Nobody finds private posts or posts with a password, not even those who may read them. The index leaves both out, so that no
  result, count or correction can give away what is in them. Where WordPress has to answer, somebody who is logged in doesn't find
  posts with a password either.
- What the owner has left out is not found, and neither are posts that filters leave out of the index. That is so when WordPress
  has to answer, too, unless a plugin wants it to.
- Post types that the owner leaves out are not found unless a query names them, not even when WordPress has to answer.
- Nobody finds a post by a word that only members may read in it, not even a member. WordPress finds it, and so tells everybody
  what is in the text.
- WordPress looks in what is stored. So it finds a post by the name of a shortcode or by hidden text, and not by the text of a
  synced pattern. With this plugin it is the other way round.

WordPress still answers what the index can't: searches in the admin and from the editor, for drafts or media, for a "quoted
phrase", with an -excluded word, for post types that are not indexed, and for an app of somebody who may edit posts.

TablePress goes through all its tables on each search, and adds a condition when a word is in one. With that condition the index
could not answer, and it has the text of the tables already. So this now happens only for searches that WordPress answers. Before
its version 2, TablePress isn't there in WP-Cron, so the index may lack the text of the tables. Then nothing changes.

### Ranking

BM25F [2]: the weights apply to the counts of a word in each field *before* they are combined, so a word in both title and
content is not counted twice at full value. What was changed because it measured better (nDCG@10):

| | nfcorpus | scifact | fiqa | trec-covid |
|---|---|---|---|---|
| First version | .294 | .635 | .187 | .545 |
| A title worth 5 and less preference for short ones, terms marked down for being less near after saturation, 20 words, all words only if 30 posts have them, unknown words ignored | .310 | .702 | .264 | .598 |

In a product number a plain word says little. "BAG-104" may be a sleeping pad, and with the weight of a SKU its "bag" put the
pad before all sleeping bags. So what was typed decides what the number is worth:

| Typed | In a field with product numbers |
|---|---|
| Three characters or more with a digit: "bag104", "BAG-104", "104", "bag-1", and all parts of "BAG-1-RED-XL-UK" | the whole weight |
| Exactly all of a number without digits, with its dashes: "woo-hoodie" | the whole weight |
| Any other word: "bag", "42" | next to nothing (1/4096), so the product is found, but after those that have the word elsewhere |

It is that little because numbers add up: a product with a hundred variations has "bag" a hundred times, and a hundred words that
begin with it.

The index needs nothing for that. `Reading` knows what was typed, and `Engine` which fields have product numbers: `meta:_sku`, and
those that an add-on announces with `is_code`.

Measured and not used:

- **Porter's second stemmer** ranks .001 to .009 worse than his first, which is within chance.
- **Posts with more of the words always first** is significantly worse on two of three collections.
- **Passing over blocks that can't have one of the best posts** (block-max indexes [6]) was built and taken out again. There was
  little to pass over, for in nearly every part of a site is some good post. For that little, each search had to find out how good
  each block can be at best, and unpacked those that lie across two parts twice. Without this and without zlib two very common
  words take 14 ms instead of 50, with the same results.

### Typos

About 80 % of misspellings are one wrong, missing, extra or swapped letter [3]. So most of the letters are still there and in
order, and one regular expression finds all words that can be meant (`WordLists`). It goes over the words that have about as many
letters, and 246,000 words are 4.5 MB. PHP then orders what it finds by edit distance, and by how common the words are.

The first versions looked words up by what is left of them without a letter or two [4]. That was as fast, but the table for it was
seven times as large, and each new word had to be written in up to 29 places.

The word that was probably meant then stands for its other forms too, as if it had been typed right: "jaket" finds "jackets".
Without that, a typo cost more than it had to. With one made-up typo in each search, nDCG@10 went from .303 to .308 on
nfcorpus (p = .002), from .673 to .677 on scifact (p = .05) and from .556 to .559 on trec-covid (p = .34, so within chance).
It takes about 1 ms more for each misspelled word on the 171,332 posts of trec-covid.

One mistake is looked for in words of four to seven letters, up to two in longer ones, and none in words with digits. Compared
with the trigrams of the first version, this finds the word that was meant for 81 % of made-up typos in words of four or five
letters instead of 74 %, and as many in longer words, two to four times as fast.

### The word that was meant, above the results

Somebody types "oak cabnet" and reads "Showing results for oak **cabinet**" above the results, so they know why they see them.

- **It names one word, where the search may have looked for several.** That is the nearest one, and of those the most common.
- **A post on the page must have that word,** in a field that counts. Otherwise it could be a word that only stands in posts which
  this visitor can't see. Many plugins take such posts away only after the search (`the_posts`), and the index learns a moment
  late that a post was made private. So `Findings` notes which posts of the page have which of the words, and `Corrections` looks
  at the posts again when the query has run. If another plugin shows a different title, the word must be in that one. And
  when another plugin gives its own results, nothing was corrected in them.
- **Only a word that the site doesn't have is corrected.** So nobody reads this because of a synonym, another form of a word or an
  unfinished one. There is no link to search for what was typed, because it would always lead to an empty page.
- **Everything else stays as it was typed** (`CorrectedSearch`). In a script without spaces, such as Japanese, two characters are
  corrected and not a word. Then nothing is shown.
- **The word is written as the posts on the page write it.** The index has its words without accents, "etagere" for "étagère". So
  `Corrections` looks for it in the title, the names of categories and tags, the excerpt and the text of five posts, and of a long
  text in the first 100 KB. What only a shortcode prints, and the values of custom fields, aren't looked at. Then the word is
  written as in the index.
- **It is a plain paragraph** without a style or a script. What was typed is escaped, and "[" too: when the block stands in a text,
  WordPress runs the shortcodes after the blocks, and then anybody could run one with an address. `<bdi>` keeps a search from
  left to right in order on a page from right to left. It is an ordinary part of a new page, so a screen reader comes to it
  right before the results, and nothing has to announce it.
- **It stands on the later pages of the results too.** Themes repeat their heading there, and a link can lead right to the second
  one. Each page names a word that is on it, so it can be another form of the same word. If none is, nothing is shown.
- **It changes together with the results.** A list of posts can show its next page without loading everything again, and then
  WordPress replaces only what is marked as a region. So the paragraph is one where it stands outside of that list. It can't
  appear later when the first page had none.
- **A page on which nothing was corrected does nothing for it.** The block isn't registered, and none of the three classes is loaded.
  Only where an owner has put the block into the template it is registered and stays empty. WordPress loads the whole page again
  for the next results when there is a block among them that it doesn't know.
  After a correction the index is read once more if more than 500 posts have the word. On 6,000 posts that takes .3 to .6 ms.
  Everything else comes from posts that WordPress has read anyway. Finding out how a word is written takes less than .2 ms if a
  title has it, and 2 to 4 ms in a text of 100 KB. What is found in the index is kept in the object cache together with the page.

Nobody has to do anything for it, so it must find its place above the results by itself:

| The page | Where the paragraph comes in |
|---|---|
| Blocks | Before the list of posts or products whose query is that of the page, and as wide. If the list goes from one edge of the window to the other, before the block around it, where the theme keeps texts away from the edges. |
| A classic theme | When the loop of the page begins (`loop_start`). Not in the head of the page, where some plugins read the posts. |
| The same, with the loop in a `<ul>` or `<ol>` | Only list items may stand in there, so it is moved before the list in the finished page, which is held back until then, as for [the marks](#the-passage-with-the-words-in-each-result). |
| A template without a head | Nowhere. It answers a script, mostly in JSON, and the paragraph would break that. |
| A theme that makes the results first and the head afterwards, as with Blade | When the loop begins. What is made before the head is held back in an output buffer there, and that tells it from the JSON. |
| Astra, Blocksy, Neve | At an action of the theme above its grid. In the loop it would become one of the posts in the grid. |
| GeneratePress, Twenty Sixteen, Twenty Nineteen, Twenty Twenty, Twenty Twenty-One | As in other classic themes, with the class that the theme gives to a text. Without it the paragraph would touch the edge of the window. |
| Sydney | In the loop, with the class for a row of its own. This theme has no action above its grid, and without the class the paragraph would take the place of the first post. |
| WooCommerce's own templates | At `woocommerce_before_shop_loop`. This is not in the add-on, because a shop without it would have the paragraph among its products. |

The owner can put it somewhere else with a block or a line of code ([HOOKS.md](HOOKS.md#corrected-words)). It is shown once: the block
in the template always wins, and otherwise whatever comes first on the page. The editor offers the block from WordPress 7.0 on,
which needs no script for it. Some lists need this help: a grid of `<div>` in a classic theme that isn't named here, and the
lists of other page builders, where the notice may be missing or stand in the grid.

`tests/WordPress/CorrectionNoticeTest.php` makes whole pages. They were also looked at in a browser, with four block themes and 18
classic ones, and a search for products with 16 of these.

### The passage with the words, in each result

Most themes show the first lines of each result, whatever somebody has searched for. Here it is the passage where the words stand,
and the words are marked. Owners don't have to do anything for it.

**What may be shown.** A passage for every word that somebody types could give away a whole text, piece by piece. So these rules come
before all others:

- **It is cut from the text of which WordPress makes its own excerpt,** after `the_content` and all plugins that change something
  there, and before WordPress cuts off all but the first words (the filter `wp_trim_words` has both). It is used only if it is exactly
  what `the_content` has given last. If a theme makes an excerpt straight from the database, no plugin had a chance to protect it, and
  only the words that it shows anyway are marked.
- **The last word is that of the other plugins.** If one puts something else in place of the excerpt afterwards, that is what people
  see, and a theme that cuts once more cuts that.
- **No passage of a post that only members may read.** Some membership plugins protect only the page of the post and leave the text
  as it is in lists. There WordPress shows the first words, and it goes on doing that. The plugins are asked when the page is made,
  always for somebody who isn't logged in, 20 posts at a time. The index would not do: it hears of a new rule a moment later. That
  was tried with all of them, and with WP-Members and Paid Memberships Pro that moment would have shown the text.
- **No passage at all next to a membership plugin that nobody can ask,** such as MemberPress, until somebody answers
  `ikes_fast_site_search_members_only`. The same next to an old version that can't be asked yet, and when asking ends with an error. The
  settings page says so.
- **No passage of a post that has a part which may be hidden from some people.** For an excerpt WordPress takes what stands in a group, in
  columns, in a list and in the rows of some plugins, and never asks the group itself whether it is shown. So with a passage from any
  place, a search for "garden gate" showed a sentence for members out of a hidden group, with Block Visibility, Paid Memberships
  Pro, Ultimate Member, Members and Kadence Blocks, and on WordPress 6.9 with its own "Hide". The Indexing context is asked for each
  post (`IndexingModule::may_hide_parts_of()`), and `HiddenBlocks` decides by the same rules as what the index takes at
  first after a save. A block with others in it counts as one that may hide them if it has the setting `blockVisibility` or `bindings`, if
  a plugin makes it each time it is shown, or if there is a plugin that can hide any block and the block has a setting that
  isn't known to be harmless. The blocks are read only where one of these can be. It is careful: a post in
  a row of Kadence Blocks always shows its first words, also if the row is for everybody.
- **WordPress leaves out of an excerpt** what stands in shortcodes, synced patterns and blocks of other plugins, and behind "Read more". A
  word that is only there shows the theme's excerpt. It could be got, but a plugin may protect just that part on the page of the post.

**An excerpt that the owner has written** stays, and the words in it are marked. It may be all of a text that people should see in a list.
The setting `passage` of the option below changes that, also when marks are off. With "always", an excerpt without any of the words
makes room: WordPress makes one as if there were none, if the text has a word at all, and the passage is cut from that. If there
is none in what this visitor may read, the owner's stays. With "never", each result shows what the theme would show without this
plugin. No setting and no filter shows a passage against the rules above.

**Which words.** Those that the search has looked for (`Ranking::patterns()`): other forms, synonyms, the right spelling, and all that go
on where the last one ends. Words that a post can do without, such as "the", are not among them. They are kept in the object cache
together with the page. `SearchedWords` reads the text by the rules of `Tokenizer`, so "l'homme" has "homme" in French. Tests compare
both with 1,500 texts made of odd words. Only "×" between two digits is read as "x" here, because WordPress shows "2x4" as "2×4".

In scripts without spaces a search looks for pairs of characters, and these are in many other words too. Thai "กาแฟ" is coffee, and its
first half "กา" is in nearly every sentence. So where all that was typed without a space stands together somewhere in a text, only that is
marked there. Where it doesn't, the pairs are marked, because the post was found by them.

**Which passage** (`PassageFinder`). As long as the theme wants it, and with as many different words as it can hold: the rarest first,
then those nearest to each other. The first of them is in the first third and has at most 12 words or 40 characters before it, because
many themes and the block "Excerpt" cut once more. At the end of a text it may be in the first half, and the passage is shorter there. A
text that fits as a whole is shown from its beginning.

A passage begins with a sentence if one begins there, or with "…" and a few words. The row of a table is like a sentence, but its cells
aren't: "9mm" says little without the "Caliber" before it (`PlainText`). In languages without spaces a passage can begin and end after each
character, and counts characters where WordPress does. It never begins or ends in the middle of a marked word.

It doesn't read all of a text if it need not. It goes through it in pieces of 600 bytes or more. A quick look tells which of the words
may be in a piece, and only where there may be a better passage than before, it finds out where they stand. With 16,000 random texts and
searches the passages were the same as from reading everything.

**How marks get through a theme.** Many themes take all tags out of an excerpt or show them as text. So until the page is finished, two
characters that nobody sees stand around each word. `MarkedPage` then makes `<mark>` of them. What a theme has put into an attribute, a
script, a title, a text field or an address only loses them, and so does half of one that is left when a theme cuts after so many
bytes. Without the marks the page is to the last byte what it would be otherwise. A template that answers a script gets plain text.

- **Nobody can know the characters.** Each page gets two others, out of 3,600 for which Unicode has no meaning (U+E01F0 to U+E0FFF).
  With the same two each time, somebody could write them into the address of a search and have them taken out of the page.
- **They are taken out of JSON with exactly their own backslashes.** In JSON one of them is `\udb40\uddf0`, and in JSON inside of JSON
  `\\udb40\\uddf0`. One backslash too few leaves another behind, and that takes away the meaning of the quote that comes next: then a
  script stops, or goes on with what a stranger has typed. What stands before the second half tells how many belong to the first. So
  also somebody who guesses them can only have pairs of backslashes taken away. `MarkedPageTest` writes 280 odd texts in 30 ways that
  themes have, and compares each byte.
- **The page is held back in a buffer of our own** (`RunningTemplate`), only when there is a result. WordPress 6.9 and newer have one
  too, but any plugin can turn that off for all pages, as Elementor does. Ours is inside of it, so whoever changes the page there gets
  a finished one. If a theme ends it early, no characters are put in from then on.
- **Ours ends before all others,** first of all on `wp_footer`, or on `shutdown` where a theme doesn't have that. Yoast SEO and others
  begin a buffer before the template and take the page out with `ob_get_clean()`. If ours were still open then, they would get what is
  in ours, with the characters in it, and PHP would throw away the finished page.
- **JSON counts as JSON also when it doesn't say so.** Some templates answer a script without a word about the type. What begins with a
  bracket or a quote gets no `<mark>`.

**In HTML that stays as it is** (`MarkedHtml`), each word is marked where it stands, and no other byte changes. That is a written
excerpt, and the whole text where a theme shows that and no excerpt, as Twenty Twenty-Five does. Nobody sees more of it than without
marks. Only what people read is marked: not comments, tags and attributes, scripts, styles, forms, buttons, `<pre>` (some scripts make
diagrams of it), drawings and formulas, what is only there for old browsers, text for screen readers only (WordPress's class
`screen-reader-text`), shortcodes that a theme runs later, and `{{ … }}`, which Vue and others compute. Tags and comments end where they
end for a browser. In two million pieces of random broken HTML its parser saw the same as before, but for text that stands in a table
and in no cell, or an attribute with the end of a drawing in it. A word that is partly bold gets a mark for each part. A text of more
than 300 KB stays without marks.

**The color comes from the theme's text** (`MarkStyle`), because nobody has looked at the page before. Behind the word is a gray that
depends on how light the text is: a light one (#d3d3d3) behind dark text, and a dark one (#3c3c3c, or down to #212121 if the text is a
middle gray) behind light text. It is solid, so it doesn't matter what the theme has there: a card, a picture, or a page that is dark at
night. Text that isn't dark enough for the light gray gets a little darker in the mark, and text that is see-through gets solid.

So a marked word has a contrast of at least 4.5 : 1 with each of the 16.7 million colors that a text can have. In Chromium and Firefox
6,000 of them were measured. In two cases nobody can promise that: where a whole element has `opacity`, the page shines through the word
and its mark, and with colors that only some screens have (outside of sRGB) it went down to 4.2.

A marked word is also bolder, so nobody has to see the color. That helps where the page is about as gray as the mark, too. Browsers that
don't know how to do this have a thin line under the word instead. A mark is a little wider than its word but moves nothing. Measured in
Chromium on 2027-01-02, as the contrast of a marked word, without the mark in brackets: Twenty Twenty-One 8.9 (10.0), nearly black on
white (#111111) 12.6 (18.9), dark gray on white (#333333) 8.4 (12.6), nearly white on a dark page (#eeeeee on #131313) 9.5 (16.0), and white
on the blue of WordPress (#2271b1) 11.0 (5.2). In 21 looks of a page axe finds fault with a mark only where an element has `opacity`, and
there the text is too weak without a mark too. With forced colors a mark has the colors that the visitor has chosen.

The option `ikes_fast_site_search_marks` has `on`, `look` ("color", "line" or "bold"), `color` ("auto" or a color such as "#ffd54f") and
`passage` ("automatic", "always" or "never"), which says what a result shows and counts without marks too. What is missing there or
can't be read is as it was after installing. On a color that somebody has chosen, the word is black or white, whichever has more
contrast to it. One of them always has 4.5 : 1, also in a theme that gets dark at night. So nothing that was measured in a theme has to be
kept. Without marks the passage stays. The style is in the head of a page on which something is marked, and nowhere else.

**Only the page's own list.** Feeds, the REST API, the head of the page, other lists of posts and results from WordPress or another
plugin stay as they are. So do themes that show neither an excerpt nor the text.

A theme that takes the posts out of `$wp_query->posts` itself, without `the_post()`, gets no passages and no marks. WordPress doesn't say
then that this is the page's list, and it could as well be one in a sidebar.

**What it costs,** on a page of ten results with Twenty Twenty-One, measured on 2027-01-02 with the version before it and this one in
turns:

| The ten posts | Before | With the passages | Median of the differences |
|---|---|---|---|
| 150 words each | 22.4 ms | 25.2 ms | 2.8 ms |
| 150 words each, found by their titles only | 22.9 ms | 24.8 ms | 1.9 ms |
| With written excerpts, whether they have the word or not | 19.5 ms | 20.5 ms | 1.0 ms |
| 5,000 words each | 53.9 ms | 61.3 ms | 7.2 ms |
| 5,000 words each, twelve common words typed | 55.3 ms | 75.8 ms | 20.2 ms |
| Lists of 500 product numbers that all begin with "QZ", "qz" typed | 52.3 ms | 63.5 ms | 11.1 ms |
| With the setting "always": 150 words each, with written excerpts that don't have the word | 19.5 ms | 25.6 ms | 6.2 ms |
| With the setting "always": 5,000 words each, with written excerpts that don't have the word | 20.0 ms | 71.8 ms | 51.4 ms |

In the last two WordPress makes ten excerpts that it didn't have to make before. As many posts without written excerpts cost the same
with WordPress alone.

Ten whole texts of 5,000 words in Twenty Twenty-Five take 89.8 ms instead of 78.6. Most of that is the search for the words. Whether a
part may be hidden takes .6 ms for ten posts of 26 KB, and about 3 ms where a plugin can hide blocks.

A page without a search and one that finds nothing load no file of this and ask the database nothing more. A page of results asks for
the option with the marks, until somebody has saved it once. Then WordPress loads it with all others. Next to a page builder the layouts
of the ten posts are read, and with a membership plugin come its own answers for these posts: .3 to 6 ms for ten protected ones, with the
seven that could be measured.

A plugin that keeps the finished excerpt or the whole card of a post, and shows it on other pages again, would keep the passage of one
search. `ikes_fast_site_search_shows_passage` ends that for a site.

## The settings page

An owner can't know whether a title should count 5 or 6. They can see which of two results belongs at the top. So the page
shows the results of their own site next to the controls, and a control changes them while it is dragged.

- **The preview is the real search.** It runs the same code with other settings, filters of other plugins included, and
  compares the places with those that visitors get now. To those filters it says that it is the search of the page. Only what a plugin does to the order of the query itself is missing:
  the add-on for WooCommerce puts the product first whose number was typed, and the preview doesn't. `Findings` collects what
  speaks for each post by field, and the settings page lists the fields that counted most first. On the 171,332 posts of
  trec-covid the server needs 9 ms for that in the median of 16 searches, and up to 23 for very common words.
- **The browser ranks by itself while a slider moves.** Asking the server for each step showed 11 orders in a whole drag, and
  fewer when it is far away. So after each answer the page asks for the *evidence* too: the amounts that go into the formula,
  for all posts found if they are few, or else for the best ones as things are and with each weight at its highest and at 0
  (`FindContenders`). `ranking.js` puts them into the same formula as `Relevance`, 2 ms after a step. On trec-covid the
  evidence takes up to 28 KB and, in the median of the same searches, 12 ms, but nobody waits for it.
- **The server has the last word.** It is asked again after each change, one question at a time and always about the latest
  settings, so an old answer never comes after a new one. Without the evidence, or when another plugin's filter changes the
  weights too or limits where a search looks, the page waits for the server. So it does when the search has looked for other
  words than those that were typed, because another weight may find those.
- **Both rank alike,** which is tested. `tests/Searching/BrowserRankingTest.php` writes what the server says about many
  searches and weights to `tests/scripts/rankings.json`, and `ranking.test.js` compares the browser with it. That found a case
  where they differed: with fewer than 30 posts that have all the words, those with only some of them follow, and the browser
  didn't know these. Now `Breadth` says how far a search goes, and the preview says whether it has all posts (`has_all`).
- **The custom fields are shown with what is in them,** not as the names in the database. `ValueKind` tells texts and codes
  from numbers, dates and data that nobody searches for, `FieldNames` finds what people call a field, and each one says
  which search would find something with it. Private ones are marked, because everybody can search what is indexed.
- **Motion shows where something went,** and nothing else. Results slide to their new place on springs that can change course at
  any moment. What the keyboard does is there at once, and with less motion asked for, everything is.
- **What opens or closes really gets higher or lower,** a little in each frame (`Fold` in `motion.js`). Before, the page changed at
  once and then only looked as if things were still on their way, so texts lay over each other for a tenth of a second and
  buttons hung out of their cards. Moving the page itself costs a layout per frame, but no frame is lost by it. CSS can't do
  this alone yet: `interpolate-size` is missing in Firefox and Safari. A row that is closing is marked with `data-leaving`: it
  can't be used any more, is no part of the settings, and comes back from where it is when somebody undoes it.
- **Each control is the browser's own underneath:** the sliders are `input type="range"`, so keyboards, screen readers and touch
  work as everywhere. What only the eye gets from the moving results is also said: which result is first now, and how far each
  one moved. There are no shortcuts of a single letter (WCAG 2.1.4), and Ctrl+S, Ctrl+Z and Ctrl+Shift+Z do what they always do.
- **Nothing is saved by itself.** Visitors keep their results until the owner saves. Until then each change can be undone, and so
  can discarding all of them. Each weight, the synonyms, custom fields, kinds of content and rules are sent only when they were
  changed, so a page that has been open for long doesn't bring back what somebody else has changed since. The answer says what is
  saved now, and the page shows it, but for what was changed there while it was saving. WordPress says the same when the database
  has refused something as when nothing was new, so the plugin compares before it says that something is saved. Two people who
  save within the same moment can still undo one another's changes, as everywhere in WordPress.
- **The page opens also when the index is broken,** because the button for a new one is on it. A table can be missing, as after half
  a copy of a site, or damaged, as after a crash. Only the preview and the numbers of posts are missing then. After an update that
  splits texts into words in another way, the page also says that there is no index yet, and begins with the new one.
- **The page takes two words for the same when the index does.** `text.js` takes accents away like `Tokenizer`, and the server says
  what the language of the site makes of the letters that aren't the same everywhere: "ö" is "oe" in German, and "schon" and
  "schön" are two words.
- **Each tab has an address of its own, and all of them are on the page.** They are links that work without JavaScript, and the
  sections of the other tabs are only hidden. So there is one set of changes and one bar to save them. Undoing something, or
  saving while something is wrong, goes to the tab where that is. A new tab is a line in `SettingsPage::tabs()` and sections that
  say `data-on`.
- **What is left out is said in words,** such as "Everything in Trail Reports", with the number of posts that visitors can't find
  because of it. A rule is made as a sentence, and it says how many posts it would leave out before anybody chooses it. Where there
  are more than 500 categories or pages, a part of the name is asked for, because nobody finds anything in a longer list. Two pages
  with the same name have the end of their address after it, and two custom fields that are called the same have their key. A page
  with two spaces or HTML in its name always has its address, because nobody can look for all the ways to write that.
- **A single post is left out where it is edited:** in the block editor, in the box with the button "Publish", and with quick edit and
  bulk edit (`LeaveOutCheckbox`). Whoever may edit a post may decide it. WordPress lets a plugin add to quick edit only with a
  column of its own in the list, so there is one without a name that nobody sees or can turn on. `quick-edit.js` takes its ID away,
  or WordPress would keep the name with each user who hides another column.
- **The page works on the index while it is open,** two seconds per request, and shows how far it is. So an index gets
  ready on a site where WP-Cron doesn't run. Posts that have to be printed it leaves to `wp-cron.php`, which it calls itself,
  because whoever sees this page is logged in. So it does with all posts on a site with a membership plugin, because some of these
  say in the REST API that nothing is protected. An argument in the address says that this is about the index (`Worker`). Each such
  call does at least one thing, also where WordPress takes long to start, and what is left stays on WordPress's list for the next. On a
  site that can't call itself, WordPress tries in vain to start WP-Cron, and with each try it keeps others out for a minute.
- **Marked words are shown in the site's own page of results,** in a frame, for a word that the site has. Each color and look is drawn
  into it at once with the same style that visitors get, also while marks are turned off. Only for another choice of passages the page
  is asked for again. Its address has a nonce, and only whoever may change the settings gets marks by it (`FramedResults`). For everybody
  else, and for the owner with a link that somebody has sent, it is an ordinary page of results. No cache keeps it.
- **Nothing in that page can be used.** It is `inert` from its first byte, so a theme can't take the keyboard away from the settings, and
  the frame lets it send no form and open no window. The scripts of the theme run, because in some themes nothing is seen without
  them. So do those of a plugin that counts visitors, if it also counts people who are logged in. The page is only asked for when
  somebody opens the tab. After that the keyboard can scroll it, and a line around it shows that it does. CSS can't tell when the
  keyboard is in a frame, so a script listens for it.
- **The contrast is measured in that page** (`colors.js`): the word on its mark, and a line under it on the page, as WCAG counts them.
  Opacity and colors that let something through are counted in, and the worst mark on the page counts. Where a picture is behind the
  text, and on a device that shows colors of its own (forced colors), the settings say that nobody can measure it. WCAG only counts how
  bright colors are, and yellow on white has 1.07 : 1 although everybody sees it. So whether a color can be told from the page goes by
  how far apart the two are in sRGB. When a color or a line is too weak, the settings offer one like it that isn't.
- **Where that page can't be shown, there is an example in its place,** in light and dark, and a sentence says why: the site forbids
  frames (`X-Frame-Options` or a content security policy) or has another address than the admin, the theme shows only titles or whole
  texts, or none of three common words is in an excerpt. A theme tells by the filters it uses: with `get_the_excerpt` it
  shows excerpts, and with `the_content` whole texts. For those the settings say how to get short ones.
- **It says what is true.** When too many posts failed, a new index is not used, and the page names them with the reason
  instead of showing progress that will never end. Weights, synonyms and rules count at once, and the page says so. Custom fields
  and kinds of content need a new index, and until visitors have it, the index is `outdated`, also when the new one can't be started yet.
- **Other requests don't pay for it.** The page and the checkbox are registered only in the admin and for the REST API, and there they
  read nothing until somebody asks. Only `manage_options` gets an answer from the routes of the page. A page of results loads nothing of
  the frame.
- **It is plain PHP, one stylesheet and a few small scripts,** without a build step or a framework. Each script does one thing,
  and they share only `window.ikesFastSiteSearch`.

## Tests

- `tests/Language`, `tests/Indexing`, `tests/Searching`, `tests/Administration`: rules, without WordPress or a database.
- `tests/WordPress`: a real site. These compare results with WordPress's own, break the connection in the middle of a
  transaction, let two processes compete, change posts while an index is being made, print shortcodes that do everything they
  should not, show pages of results in themes that do all kinds of things to an excerpt, and use the settings page's routes as each
  kind of user. CI runs them on MySQL 5.7 and 8.0 and MariaDB 10.11, on
  WordPress 6.5 and the latest, and on a network.
- `tests/plugins`: a script that tries the real membership plugins on a site that has them. For each kind of rule it looks at the
  page, the search and the excerpts of the results as a visitor, before, during and after. Another one does the same with the real page
  builders, and with plugins that hide parts of a page.
- `tests/scripts`: the ranking in the browser and what the scripts of the settings page and the editors decide, with Node.js and
  nothing else.

## Add-ons

What another plugin needs is in an add-on of its own, such as Fast Site Search for WooCommerce. So nobody loads code for a plugin
that they don't have, and an add-on can change without a new version of this plugin. The rules for one:

- **It uses only this plugin's public interface,** which is its [filters and actions](HOOKS.md). Whatever it needs
  from the core becomes a documented filter that anyone can use.
- **On a page without a search it loads one small file and one class, and runs no query.** It has a test for that.
- **It never makes a visitor wait for an outside service,** and never adds to the index what a visitor who isn't logged in
  can't read.
- **It announces its fields** with `ikes_fast_site_search_added_fields`, so its owner sets what they are worth on the same page as
  everything else, and the index follows when it is turned on or off.

Being separate costs almost nothing. Eight add-ons of 900 lines each made loading all plugins of a page take 0.69 ms instead of
0.60 with the same code inside this plugin (measured 2026-12-30, with PHP's code cache). Loading all of their code on every page
cost more than that: 0.75 ms, or 5.6 instead of 3.0 without the code cache.

In this plugin itself is only what keeps a site with another plugin from going wrong. That is the support for membership plugins
and for the pages of WPGraphQL. A site without these loads one class of it in the admin and for the REST API, and none on other
pages. It also knows TablePress, which would keep the index from answering, and [the places above the results](#the-word-that-was-meant-above-the-results)
in some themes and in WooCommerce. As a built-in default so shops work out of the box, it
indexes `_sku`, weighs `meta:_sku` at 5, and lists the SKU slider when a `product` post type exists.

## Later

- **Phrase search** needs the positions of words, or a second look at the text of the posts that were found. Either may come
  later without harm: a new layout is a new generation, and WordPress answers until it is ready.
- **Clicks could tune the weights.** Visitors click the top results more whatever they are, so raw clicks mislead; propensity
  weighting corrects for that [5]. It needs much traffic.

## References

1. Järvelin, Kekäläinen. Cumulated gain-based evaluation of IR techniques. ACM TOIS 20(4), 2002. The collections: Thakur et
   al. BEIR. NeurIPS 2021, <https://github.com/beir-cellar/beir>.
2. Robertson, Zaragoza, Taylor. Simple BM25 extension to multiple weighted fields. CIKM 2004.
   <https://doi.org/10.1145/1031171.1031181>
3. Damerau. A technique for computer detection and correction of spelling errors. CACM 7(3), 1964.
   <https://doi.org/10.1145/363958.363994>. The 80 % figure is as later surveys cite it.
4. Bocek, Hunt, Stiller. Fast similarity search in large dictionaries. University of Zurich, 2007.
5. Joachims, Swaminathan, Schnabel. Unbiased learning-to-rank with biased feedback. WSDM 2017.
6. Ding, Suel. Faster top-k document retrieval using block-max indexes. SIGIR 2011. <https://doi.org/10.1145/2009916.2010048>
