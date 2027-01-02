# Hooks

Other plugins may rely on these and on nothing else. Each is documented where it is applied.

| Filter | What it changes | From when |
|---|---|---|
| `ikes_fast_site_search_post_types` | Which post types are indexed (overrides the settings page) | the next index, started on the hourly check or a manual rebuild |
| `ikes_fast_site_search_taxonomies` | Which taxonomies are indexed | the same |
| `ikes_fast_site_search_meta_keys` | Which custom fields are indexed (overrides the settings page) | the same |
| `ikes_fast_site_search_stemmer` | How the forms of a word are recognized | the same |
| `ikes_fast_site_search_added_fields` | The fields that a plugin adds with the next two: their names on the settings page, their usual weights and their versions | a new index, soon after a plugin is turned on or off, else on the hourly check |
| `ikes_fast_site_search_prints` | Whether the index has what a block or a shortcode shows, by its name | the same |
| `ikes_fast_site_search_post_ids` | Which posts are indexed. Visitors don't find the others, not even by a phrase, which WordPress answers | when a post is read next |
| `ikes_fast_site_search_batch_fields` | The fields of many posts at once, for a plugin that loads its own data | when a post is read next |
| `ikes_fast_site_search_fields` | The fields of one post | when a post is read next |
| `ikes_fast_site_search_members_only` | Which posts only members may read. Of these the index has only the title, the terms and the author, and results show no passage of the text | within an hour, or soon after the action below. The passages at once |
| `ikes_fast_site_search_weights` | What each field is worth | at once |
| `ikes_fast_site_search_synonyms` | What else to look for when a word is typed (one-directional) | at once |
| `ikes_fast_site_search_corrects` | Whether typos are corrected in a search | at once |
| `ikes_fast_site_search_notice` | What stands above the results when a typo was corrected | at once |
| `ikes_fast_site_search_shows_passage` | Whether a result shows the passage where the searched words stand, or the excerpt that the theme would show | at once |
| `ikes_fast_site_search_answers` | Whether the index or WordPress answers a search. Say no, and WordPress also finds the posts that are not indexed | at once |
| `ikes_fast_site_search_cache_query` | Whether the results of a search are kept in the object cache | at once |

`do_action( 'ikes_fast_site_search_reindex', $post_ids )` has posts read again, for data that WordPress doesn't know of, such as what
a shortcode takes from a table of its own.

An owner can leave out posts as well, on the settings page or with a checkbox where a post is edited. Whoever may edit a post sees
and changes this in the REST API too, in the field `ikes_fast_site_search_left_out` with `context=edit`. It works at once.

Once an hour the action `ikes_fast_site_search_check` runs, and the index is compared with the site. A plugin that hides posts can use
it to look for what nobody told it of.

[Corrected words](#corrected-words), below, has an action that shows the notice about them, and a filter that tells which they are.

The index gives its answer in WordPress's filter `posts_clauses_request`, with the priority `PHP_INT_MAX`. It is added as soon as
this plugin is loaded. So a filter with the same priority that is added on `plugins_loaded` sees what became of the search.

The index has what blocks and shortcodes show to somebody who isn't logged in, unless a word in the name tells of something
other than the post's own content, such as "posts" or "login". This is how a site decides otherwise. A block has a slash in its
name:

```php
add_filter( 'ikes_fast_site_search_prints', fn ( $prints, $name ) => match ( $name ) {
	'our_events'  => true,
	'acme/ticker' => false,
	default       => $prints,
}, 10, 2 );
```

A plugin that adds a field announces it as well. Then the owner can set what it is worth, and it is in the index soon after the
plugin is turned on:

```php
add_filter( 'ikes_fast_site_search_added_fields', fn ( $fields ) => $fields + array(
	'barcodes' => array( 'label' => fn () => __( 'Barcodes', 'my-plugin' ), 'weight' => 5 ),
) );
add_filter( 'ikes_fast_site_search_batch_fields', function ( $fields, $post_ids ) {
	foreach ( my_barcodes_of( $post_ids ) as $post_id => $barcode ) {
		$fields[ $post_id ]['barcodes'] = $barcode;
	}
	return $fields;
}, 10, 2 );
```

If the field has product numbers such as BAG-104, add `'is_code' => true`. Then "BAG-104" and "104" count with the whole weight, but
"bag" finds the product only after those that have the word in their name or text.

A plugin that keeps posts for its members says which they are. It is asked about some posts at a time, while nobody is logged in
and no page is shown. [`Membership/`](../src/Indexing/Infrastructure/Membership) has the plugins that need not do this. MemberPress,
WooCommerce Memberships, Memberful, Restrict User Access, WP Fusion, Patreon WordPress and ContentProtector are not among them.

```php
add_filter( 'ikes_fast_site_search_members_only', fn ( $members_only, $post_ids ) => array(
	...$members_only,
	...my_posts_for_members( $post_ids ),
), 10, 2 );
```

There is no search function of its own, because WordPress has one. This gives the IDs of all posts, the best first:

```php
$ids = ( new WP_Query( array( 's' => 'oak cabinet', 'fields' => 'ids', 'posts_per_page' => -1 ) ) )->posts;
```

`get_posts()` needs `'suppress_filters' => false` for that. Without it WordPress searches on its own, also in the texts that only
members may read.

## Corrected words

When the site doesn't have a word that somebody typed, the search looks for the words that are spelled most like it. Above the
results then stands "Showing results for oak **cabinet**", in a paragraph with the class `ikes-fast-site-search-notice`.

```php
// No typos are corrected. The second argument is the WP_Query, to decide that for each search.
add_filter( 'ikes_fast_site_search_corrects', '__return_false' );

// They are corrected, but nothing is shown.
add_filter( 'ikes_fast_site_search_notice', '__return_empty_string' );

// Something else is shown. This is the HTML in the paragraph.
add_filter( 'ikes_fast_site_search_notice', fn ( $html, $corrections, $query ) => 'We looked for ' . esc_html( implode( ', ', $corrections ) ), 10, 3 );
```

To show it somewhere else, put the block "Showing results for…" into the template for search results. The editor has it from
WordPress 7.0 on. In a classic theme a line of code does the same, anywhere before the results:

```php
do_action( 'ikes_fast_site_search_show_notice' );
```

Both show nothing when nothing was corrected, and the notice isn't shown a second time. In a template part or a widget the block has
to come before the results too.

Code that shows results in its own way, such as a live search, asks for the corrected words of a query after it has run:

```php
$query       = new WP_Query( array( 's' => 'Oak cabnet' ) );
$corrections = apply_filters( 'ikes_fast_site_search_corrections', array(), $query );
// array( 'cabnet' => 'cabinet' )
```

Each word is there as it was typed, with the one that was looked for instead. Both are plain text, so escape them. The array is empty
when nothing was corrected, and when WordPress or another plugin answered the search. Each word that was meant is in one of the posts
that the query has given, so it gives away nothing else. If you take posts away or change their titles after the query has run, do that
in `$query->posts` before you ask. When a query gives more than 100 posts at once, only the first 100 are looked at.

## Passages and marked words

On a page of results, `get_the_excerpt()` and the block "Excerpt" give the passage where the searched words stand. A theme need not do
anything for that. An excerpt that somebody has written stays.

```php
// Recipes show what somebody has written about them, or their first lines. The second argument is the WP_Post.
add_filter( 'ikes_fast_site_search_shows_passage', fn ( $shows, $post ) => $shows && $post->post_type !== 'recipe', 10, 2 );
```

The first argument is what the owner has chosen: yes for posts without a written excerpt, for all posts or for none. Say yes for one with
a written excerpt, and it shows a passage if the excerpt has none of the words.

The words are marked in both, and in the whole text if the theme shows that with `the_content()` or the block "Content". In the finished
page a marked word is `<mark class="ikes-fast-site-search-mark">`, and its look comes from `<style id="ikes-fast-site-search-marks">` in
the head. Until then two invisible characters stand around it, others on each page, out of U+E01F0 to U+E0FFF. So somebody who keeps an
excerpt for other pages has to take them out, or had better not keep one that was made on a page of results. Where no finished page can be
changed, as in a feed or an answer in JSON, there are none.

There is no passage of posts that only members may read, whatever the filter says. `ikes_fast_site_search_members_only`, above, says which
these are. Neither is there one of a post with a group, columns or the like that may be hidden from some people. A plugin that hides
blocks is noticed if it does so with WordPress's filters for blocks, such as `render_block`.
