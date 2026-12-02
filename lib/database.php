<?php
/**
 * Database interface.
 * @package Wordpress_GitHub_Sync
 */

/**
 * Class Wordpress_GitHub_Sync_Database
 */
class Wordpress_GitHub_Sync_Database {

    /**
     * Application container.
     *
     * @var Wordpress_GitHub_Sync
     */
    protected $app;

    /**
     * Currently whitelisted post types.
     *
     * @var array
     */
    protected $whitelisted_post_types = array(
        'post',
        'page',
        'glossary',
        'newsletters',
        'course',
        'lesson',
        'fieldatlas',
        'product',
        'product_variation',
        'wp_block',
        'spt_testimonial'
    );

    /**
     * Currently whitelisted post statuses.
     *
     * @var array
     */
    protected $whitelisted_post_statuses = array( 'publish' );

    /**
     * Instantiates a new Database object.
     *
     * @param Wordpress_GitHub_Sync $app Application container.
     */
    public function __construct( Wordpress_GitHub_Sync $app ) {
        $this->app = $app;
    }

    /**
     * Queries the database for all of the supported posts.
     *
     * @param  bool $force
     *
     * @return Wordpress_GitHub_Sync_Post[]|WP_Error
     */
    public function fetch_all_supported( $force = false ) {
        $args  = array(
            'post_type'   => $this->get_whitelisted_post_types(),
            'post_status' => $this->get_whitelisted_post_statuses(),
            'nopaging'    => true,
            'fields'      => 'ids',
        );

        $query = new WP_Query( apply_filters( 'wghs_pre_fetch_all_supported', $args ) );

        $post_ids = $query->get_posts();

        if ( ! $post_ids ) {
            return new WP_Error(
                'no_results',
                __( 'Querying for supported posts returned no results.', 'wordpress-github-sync' )
            );
        }

        /* @var Wordpress_GitHub_Sync_Post[] $results */
        $results = array();
        foreach ( $post_ids as $post_id ) {
            // Do not export posts that have already been exported
            if ( $force || ! get_post_meta( $post_id, '_wghs_sha', true ) ||
                 ! get_post_meta( $post_id, '_wghs_github_path', true ) ) {

                $results[] = new Wordpress_GitHub_Sync_Post( $post_id, $this->app->api() );
            }
        }

        return $results;
    }

    /**
     * Queries a post and returns it if it's supported.
     *
     * @param int $post_id Post ID to fetch.
     *
     * @return WP_Error|Wordpress_GitHub_Sync_Post
     */
    public function fetch_by_id( $post_id ) {
        $post = new Wordpress_GitHub_Sync_Post( $post_id, $this->app->api() );

        if ( ! $this->is_post_supported( $post ) ) {
            return new WP_Error(
                'unsupported_post',
                sprintf(
                    __(
                        'Post ID %s (name %s) is not supported at this time.',
                        'wordpress-github-sync'
                    ),
                    $post_id,
                    get_the_title($post_id)
                )
            );
        }

        return $post;
    }

    /**
     * Deletes the post matching an imported blob.
     *
     * Resolves the target WordPress post from the blob's frontmatter -- by
     * explicit `ID`, then by the stored `_wghs_github_path`, then by the
     * filename slug -- and removes it. By default the post is trashed (a
     * reversible operation); set the `wghs_force_delete` filter to true to
     * permanently delete it instead.
     *
     * @param Wordpress_GitHub_Sync_Blob $blob Blob carrying `deleted: true`.
     *
     * @return int|WP_Error The ID of the post that was removed, 0 when nothing
     *                       matched (a safe no-op), or WP_Error if WordPress
     *                       failed to remove a post it did find.
     */
    public function delete_post( Wordpress_GitHub_Sync_Blob $blob ) {
        $post_id = $this->resolve_post_id_for_blob( $blob );

        if ( ! $post_id ) {
            // Nothing to delete -- treat as a no-op so a re-import of a
            // delete marker doesn't error out.
            error_log( sprintf(
                __( 'No post found to delete for %s; skipping.', 'wordpress-github-sync' ),
                $blob->path()
            ) );
            return 0;
        }

        $force = (bool) apply_filters( 'wghs_force_delete', false, $blob, $post_id );

        $result = wp_delete_post( $post_id, $force );

        if ( ! $result ) {
            return new WP_Error(
                'delete_failed',
                sprintf(
                    __( 'Failed to delete post ID %s for %s.', 'wordpress-github-sync' ),
                    $post_id,
                    $blob->path()
                )
            );
        }

        return (int) $post_id;
    }

    /**
     * Resolves the WordPress post ID a blob refers to.
     *
     * Tries, in order: the `ID` declared in frontmatter, the post carrying a
     * matching `_wghs_github_path`, and finally the slug parsed from the
     * filename. Returns 0 when no post matches.
     *
     * @param Wordpress_GitHub_Sync_Blob $blob
     *
     * @return int
     */
    protected function resolve_post_id_for_blob( Wordpress_GitHub_Sync_Blob $blob ) {
        $meta = $blob->meta();

        if ( ! empty( $meta['ID'] ) && get_post( (int) $meta['ID'] ) ) {
            return (int) $meta['ID'];
        }

        $by_path = get_posts( array(
            'post_type'      => 'any',
            'post_status'    => 'any',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'meta_key'       => '_wghs_github_path',
            'meta_value'     => $blob->path(),
        ) );
        if ( ! empty( $by_path ) ) {
            return (int) array_pop( $by_path );
        }

        // Fall back to the filename slug (e.g. posts/my-slug.md -> my-slug).
        $slug = pathinfo( $blob->path(), PATHINFO_FILENAME );
        if ( $slug ) {
            $by_slug = get_posts( array(
                'name'           => $slug,
                'post_type'      => 'any',
                'post_status'    => 'any',
                'posts_per_page' => 1,
                'fields'         => 'ids',
            ) );
            if ( ! empty( $by_slug ) ) {
                return (int) array_pop( $by_slug );
            }
        }

        return 0;
    }

    /**
     * Put a lesson in the module named in its front matter.
     *
     * Only a module of the lesson's own course is used, matched by name
     * without Sensei's " (Teacher)" suffix and read without Sensei's
     * per-user filters (see wghs_without_sensei_module_filters()). A lesson
     * already in a module of that name is left alone. When the course has no
     * such module the lesson is not changed: a same-named module elsewhere
     * would take it out of its course's outline.
     *
     * @param int    $post_id     Lesson ID.
     * @param string $module_name Module name from the front matter.
     */
    protected function import_lesson_module( $post_id, $module_name ) {
        $current = wghs_lesson_module( $post_id );
        if ( $current && strtolower( wghs_module_base_name( $current->name ) ) === strtolower( wghs_module_base_name( $module_name ) ) ) {
            return;
        }

        $course_id = (int) get_post_meta( $post_id, '_lesson_course', true );
        $module    = $course_id ? wghs_course_module_by_name( $course_id, $module_name ) : null;

        if ( ! $module ) {
            error_log( sprintf( 'WGHS: lesson %d: course %d has no module named "%s"; module left unchanged.', $post_id, $course_id, $module_name ) );
            return;
        }

        if ( function_exists( 'Sensei' ) && isset( Sensei()->course_lessons_repository ) ) {
            Sensei()->course_lessons_repository->set_lesson_module( (int) $post_id, (int) $module->term_id );
        } else {
            wp_set_object_terms( $post_id, (int) $module->term_id, 'module' );
        }
    }

    /**
     * Save an post to database
     * and associates their author as well as their latest
     *
     * @param  Wordpress_GitHub_Sync_Post $post [description]
     * @return WP_Error|true
     */
    public function save_post( Wordpress_GitHub_Sync_Post $post ) {
        $args = apply_filters( 'wghs_pre_import_args', $this->post_args( $post ), $post );

        remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
        $post_id = $post->is_new() ?
             wp_insert_post( $args, true ) :
             wp_update_post( $args, true );
        add_filter( 'content_save_pre', 'wp_filter_post_kses' );

        if ( is_wp_error( $post_id ) ) {
            /* @var WP_Error $post_id */
            return $post_id;
        }

        if ( $post->is_new() ) {
             $author = false;
             $meta = $post->get_meta();
             if ( ! empty( $meta ) && ! empty( $meta['author'] ) ) {
                 $author = $meta['author'];
             }
             $user    = $this->fetch_commit_user( $author );
             $user_id = is_wp_error( $user ) ? 0 : $user->ID;
             $this->set_post_author( $post_id, $user_id );
         }

        $post->set_post( get_post( $post_id ) );

        $meta = apply_filters( 'wghs_pre_import_meta', $post->get_meta(), $post );

        update_post_meta( $post_id, '_wghs_sha', $meta['_wghs_sha'] );

        $post_type = get_post_type( $post_id );

        // Import glossary-specific metadata (CM Tooltip Glossary plugin)
        if ( 'glossary' === $post_type ) {
            if ( ! empty( $meta['cmtt_synonyms'] ) ) {
                update_post_meta( $post_id, 'cmtt_synonyms', $meta['cmtt_synonyms'] );
            }
            if ( ! empty( $meta['cmtt_variations'] ) ) {
                update_post_meta( $post_id, 'cmtt_variations', $meta['cmtt_variations'] );
            }
            if ( ! empty( $meta['cmtt_abbreviations'] ) ) {
                update_post_meta( $post_id, 'cmtt_abbreviations', $meta['cmtt_abbreviations'] );
            }
        }

        // Import lesson-specific metadata (Sensei LMS)
        if ( 'lesson' === $post_type ) {
            if ( ! empty( $meta['course'] ) ) {
                $course_query = new WP_Query( array(
                    'post_type'      => 'course',
                    'title'          => $meta['course'],
                    'posts_per_page' => 1,
                    'fields'         => 'ids',
                ) );
                $course_ids = $course_query->get_posts();
                if ( ! empty( $course_ids ) ) {
                    update_post_meta( $post_id, '_lesson_course', $course_ids[0] );
                }
            }

            if ( ! empty( $meta['module'] ) ) {
                $this->import_lesson_module( $post_id, $meta['module'] );
            }
        }

        // Reusable block (wp_block) metadata
        if ( 'wp_block' === $post_type ) {
            $this->import_block_meta( $post_id, $meta );
        }

        // Testimonial metadata (ea-testimonials)
        if ( 'spt_testimonial' === $post_type ) {
            $this->import_testimonial_meta( $post_id, $meta );
        }

        // Product / product_variation metadata (WooCommerce)
        if ( ( 'product' === $post_type || 'product_variation' === $post_type ) && function_exists( 'wc_delete_product_transients' ) ) {
            $this->import_product_meta( $post_id, $post_type, $meta );
            wc_delete_product_transients( $post_id );
        }

        return true;
    }

    /**
     * Writes reusable block (wp_block) metadata from imported frontmatter.
     *
     * `sync_status` maps to wp_pattern_sync_status: "synced" (the default,
     * stored as an absent meta key) or "unsynced". `pattern_categories` maps
     * to the wp_pattern_category taxonomy. Keys missing from the frontmatter
     * leave the stored values untouched.
     *
     * @param int   $post_id
     * @param array $meta
     */
    protected function import_block_meta( $post_id, $meta ) {
        if ( array_key_exists( 'sync_status', $meta ) ) {
            if ( 'unsynced' === $meta['sync_status'] ) {
                update_post_meta( $post_id, 'wp_pattern_sync_status', 'unsynced' );
            } else {
                delete_post_meta( $post_id, 'wp_pattern_sync_status' );
            }
        }

        if ( array_key_exists( 'pattern_categories', $meta ) && taxonomy_exists( 'wp_pattern_category' ) ) {
            $cats = $meta['pattern_categories'];
            if ( empty( $cats ) ) {
                $cats = array();
            } elseif ( ! is_array( $cats ) ) {
                $cats = array( $cats );
            }
            wp_set_object_terms( $post_id, $cats, 'wp_pattern_category' );
        }
    }

    /**
     * Writes testimonial (spt_testimonial) metadata from imported frontmatter.
     *
     * The `testimonial` map is merged into the stored sp_tpro_meta_options
     * array rather than replacing it, so private fields that export leaves
     * out (see wghs_testimonial_private_fields()) are preserved. Private
     * fields present in the frontmatter are ignored.
     *
     * @param int   $post_id
     * @param array $meta
     */
    protected function import_testimonial_meta( $post_id, $meta ) {
        if ( isset( $meta['testimonial'] ) && is_array( $meta['testimonial'] ) ) {
            $stored = get_post_meta( $post_id, 'sp_tpro_meta_options', true );
            if ( ! is_array( $stored ) ) {
                $stored = array();
            }

            $incoming = array_diff_key( $meta['testimonial'], array_flip( wghs_testimonial_private_fields() ) );

            update_post_meta( $post_id, 'sp_tpro_meta_options', array_merge( $stored, $incoming ) );
        }

        if ( array_key_exists( 'testimonial_groups', $meta ) && taxonomy_exists( 'testimonial_cat' ) ) {
            $groups = $meta['testimonial_groups'];
            if ( empty( $groups ) ) {
                $groups = array();
            } elseif ( ! is_array( $groups ) ) {
                $groups = array( $groups );
            }
            wp_set_object_terms( $post_id, $groups, 'testimonial_cat' );
        }

        // The featured image is the reviewer's photo.
        if ( array_key_exists( 'featured_image_id', $meta ) ) {
            $thumb_id = (int) $meta['featured_image_id'];
            if ( ! $thumb_id ) {
                delete_post_thumbnail( $post_id );
            } elseif ( 'attachment' === get_post_type( $thumb_id ) ) {
                set_post_thumbnail( $post_id, $thumb_id );
            } else {
                error_log( sprintf( __( 'featured_image_id %d not found in media library; skipping for testimonial %d.' ), $thumb_id, $post_id ) );
            }
        }
    }

    /**
     * Writes WooCommerce product/variation metadata from imported frontmatter.
     *
     * @param int    $post_id
     * @param string $post_type
     * @param array  $meta
     */
    protected function import_product_meta( $post_id, $post_type, $meta ) {
        // Scalar meta keys → post_meta keys
        $scalar_map = array(
            'sku'                   => '_sku',
            'regular_price'         => '_regular_price',
            'sale_price'            => '_sale_price',
            'sale_price_dates_from' => '_sale_price_dates_from',
            'sale_price_dates_to'   => '_sale_price_dates_to',
            'tax_status'            => '_tax_status',
            'tax_class'             => '_tax_class',
            'stock_status'          => '_stock_status',
            'backorders'            => '_backorders',
            'weight'                => '_weight',
            'length'                => '_length',
            'width'                 => '_width',
            'height'                => '_height',
            'purchase_note'         => '_purchase_note',
            'product_url'           => '_product_url',
            'button_text'           => '_button_text',
        );
        foreach ( $scalar_map as $front => $meta_key ) {
            if ( array_key_exists( $front, $meta ) ) {
                update_post_meta( $post_id, $meta_key, $meta[ $front ] );
            }
        }

        // Booleans stored as yes/no
        $yesno_map = array(
            'manage_stock'      => '_manage_stock',
            'sold_individually' => '_sold_individually',
            'virtual'           => '_virtual',
            'downloadable'      => '_downloadable',
            'featured'          => '_featured',
        );
        foreach ( $yesno_map as $front => $meta_key ) {
            if ( array_key_exists( $front, $meta ) ) {
                update_post_meta( $post_id, $meta_key, $meta[ $front ] ? 'yes' : 'no' );
            }
        }

        if ( array_key_exists( 'catalog_visibility', $meta ) ) {
            wp_set_object_terms( $post_id, $meta['catalog_visibility'], 'product_visibility' );
        }

        if ( 'product' === $post_type ) {
            // Product type taxonomy (simple|external|variable). Variations don't have this taxonomy.
            if ( ! empty( $meta['product_type'] ) ) {
                wp_set_object_terms( $post_id, $meta['product_type'], 'product_type' );
            }

            // Categories
            if ( isset( $meta['product_categories'] ) ) {
                $cats = is_array( $meta['product_categories'] ) ? $meta['product_categories'] : array( $meta['product_categories'] );
                wp_set_object_terms( $post_id, $cats, 'product_cat' );
            }

            // Tags
            if ( isset( $meta['product_tags'] ) ) {
                $tags = is_array( $meta['product_tags'] ) ? $meta['product_tags'] : array( $meta['product_tags'] );
                wp_set_object_terms( $post_id, $tags, 'product_tag' );
            }

            // Shipping class
            if ( ! empty( $meta['shipping_class'] ) ) {
                $term = get_term_by( 'slug', $meta['shipping_class'], 'product_shipping_class' );
                if ( $term ) {
                    wp_set_object_terms( $post_id, $term->term_id, 'product_shipping_class' );
                }
            }

            // Default attributes (variable products)
            if ( isset( $meta['default_attributes'] ) && is_array( $meta['default_attributes'] ) ) {
                update_post_meta( $post_id, '_default_attributes', $meta['default_attributes'] );
            }

            // Featured image
            if ( isset( $meta['featured_image_id'] ) ) {
                $thumb_id = (int) $meta['featured_image_id'];
                if ( $thumb_id && get_post( $thumb_id ) ) {
                    set_post_thumbnail( $post_id, $thumb_id );
                } else {
                    error_log( sprintf( __( 'featured_image_id %d not found in media library; skipping for product %d.' ), $thumb_id, $post_id ) );
                }
            }

            // Gallery
            if ( isset( $meta['gallery_image_ids'] ) && is_array( $meta['gallery_image_ids'] ) ) {
                $valid = array();
                foreach ( $meta['gallery_image_ids'] as $gid ) {
                    $gid = (int) $gid;
                    if ( $gid && get_post( $gid ) ) {
                        $valid[] = $gid;
                    } else {
                        error_log( sprintf( __( 'gallery_image_id %d not found in media library; skipping for product %d.' ), $gid, $post_id ) );
                    }
                }
                update_post_meta( $post_id, '_product_image_gallery', implode( ',', $valid ) );
            }

            // Attributes
            if ( isset( $meta['attributes'] ) && is_array( $meta['attributes'] ) ) {
                $this->import_product_attributes( $post_id, $meta['attributes'] );
            }
        }

        if ( 'product_variation' === $post_type && ! empty( $meta['attribute_values'] ) && is_array( $meta['attribute_values'] ) ) {
            foreach ( $meta['attribute_values'] as $slug => $value ) {
                update_post_meta( $post_id, 'attribute_' . $slug, $value );
            }
        }

        // Recompute the derived `_price` meta. We write `_regular_price` (and
        // `_sale_price`) above as raw post_meta, which bypasses the WC CRUD
        // layer -- so WooCommerce never derives the active `_price` from them.
        // The result is a product with a regular price set but an empty
        // `_price`, which renders no price and no add-to-cart button on the
        // front end (published/instock notwithstanding). Loading the product
        // through wc_get_product() and saving it runs WC's price calculation
        // and persists `_price`.
        //
        // Scope: simple products and variations only. Variable parents derive
        // their price from variations and are reconciled separately in
        // import.php::sync_variable_parents(); calling save() on a parent here
        // would risk WC returning the stale `simple`-typed object cached before
        // the product_type term was written (see that method's docblock).
        if ( ( 'product' === $post_type && 'variable' !== ( isset( $meta['product_type'] ) ? $meta['product_type'] : '' ) )
            || 'product_variation' === $post_type ) {
            // Bust caches so wc_get_product() resolves a fresh object reflecting
            // the product_type term and meta just written above.
            clean_post_cache( $post_id );
            $product = wc_get_product( $post_id );
            if ( $product ) {
                $product->save();
            }
        }
    }

    /**
     * Reconstructs _product_attributes and assigns taxonomy terms.
     *
     * @param int   $post_id
     * @param array $attributes Nested attribute structure from frontmatter.
     */
    protected function import_product_attributes( $post_id, $attributes ) {
        $out = array();
        $position = 0;

        foreach ( $attributes as $slug => $entry ) {
            if ( ! is_array( $entry ) ) {
                continue;
            }

            $is_taxonomy = ! empty( $entry['taxonomy'] );
            $name = $is_taxonomy ? $slug : ( isset( $entry['label'] ) ? $entry['label'] : $slug );
            $pos = isset( $entry['position'] ) ? (int) $entry['position'] : $position++;

            // If marked as taxonomy but the global pa_* taxonomy isn't registered on this site,
            // downgrade to a local attribute so the data is preserved.
            if ( $is_taxonomy && ! taxonomy_exists( $slug ) ) {
                error_log( sprintf( __( 'Global product attribute taxonomy %s does not exist; importing as local attribute.' ), $slug ) );
                $is_taxonomy = false;
                $name = isset( $entry['label'] ) ? $entry['label'] : $slug;
            }

            if ( $is_taxonomy ) {
                $terms = isset( $entry['terms'] ) && is_array( $entry['terms'] ) ? $entry['terms'] : array();
                if ( ! empty( $terms ) ) {
                    wp_set_object_terms( $post_id, $terms, $slug );
                }
                $value = '';
            } else {
                $values = isset( $entry['values'] ) && is_array( $entry['values'] ) ? $entry['values'] : array();
                $value = implode( ' | ', $values );
            }

            $out[ sanitize_title( $slug ) ] = array(
                'name'         => $name,
                'value'        => $value,
                'position'     => $pos,
                'is_visible'   => ! empty( $entry['visible'] ) ? 1 : 0,
                'is_variation' => ! empty( $entry['variation'] ) ? 1 : 0,
                'is_taxonomy'  => $is_taxonomy ? 1 : 0,
            );
        }

        update_post_meta( $post_id, '_product_attributes', $out );
    }

    protected function post_args( $post ) {
        $args = $post->get_args();
        $meta = $post->get_meta();

        // prevent backslash loss
        $args['post_content'] = addslashes( $args['post_content'] );

        // Resolve product_variation parent from parent_slug.
        if ( isset( $args['post_type'] ) && 'product_variation' === $args['post_type'] && ! empty( $meta['parent_slug'] ) ) {
            $parent = get_page_by_path( $meta['parent_slug'], OBJECT, 'product' );
            if ( $parent ) {
                $args['post_parent'] = $parent->ID;
            } else {
                error_log( sprintf( __( 'Parent product %s not found for variation import.' ), $meta['parent_slug'] ) );
            }
        }

        // update tags
        if ( ! empty( $meta['tags'] ) ) {
            $args['tags_input'] = $meta['tags'];
        }

        // update categories
        if ( ! empty( $meta['categories'] ) ) {
            $categories = $meta['categories'];
            if ( ! is_array( $categories ) ) {
                $categories = array( $categories );
            }
            $terms = get_terms( array(
                'taxonomy' => 'category',
                'fields' => 'id=>name',
                'hide_empty' => 0,
                'name' => $categories
                )
            );
            $map = array();
            foreach ( $categories as $name ) {
                $map[$name] = 1;
            }

            $ids = array();
            if ( ! empty( $terms ) ) {
                foreach ( $terms as $id => $name ) {
                    $ids[] = $id;
                    unset( $map[$name] );
                }
            }

            // create new terms
            if ( ! empty( $map ) ) {
                foreach ( $map as $name => $value ) {
                    $term = wp_insert_term( $name, 'category', array( 'parent' => 0 ) );
                    // array('term_id' => $term_id, 'term_taxonomy_id' => $tt_id);
                    $ids[] = $term['term_id'];
                }
            }

            $args['post_category'] = $ids;
        }

        return $args;
    }

    private function get_post_id_by_filename( $filename, $pattern  ) {
        preg_match( $pattern , $filename, $matches );
        $title = $matches[4];

        $query = new WP_Query( array(
            'name'     => $title,
            'posts_per_page' => 1,
            'post_type' => $this->get_whitelisted_post_types(),
            'fields'         => 'ids',
        ) );

        $post_id = $query->get_posts();
        $post_id = array_pop( $post_id );
        return $post_id;
    }

    /**
     * Returns the list of post type permitted.
     *
     * @return array
     */
    protected function get_whitelisted_post_types() {
        return apply_filters( 'wghs_whitelisted_post_types', $this->whitelisted_post_types );
    }

    /**
     * Returns the list of post status permitted.
     *
     * @return array
     */
    protected function get_whitelisted_post_statuses() {
        return apply_filters( 'wghs_whitelisted_post_statuses', $this->whitelisted_post_statuses );
    }

    /**
     * Formats a whitelist array for a query.
     *
     * @param array $whitelist Whitelisted posts to format into query.
     *
     * @return string Whitelist formatted for query
     */
    protected function format_for_query( $whitelist ) {
        foreach ( $whitelist as $key => $value ) {
            $whitelist[ $key ] = "'$value'";
        }

        return implode( ', ', $whitelist );
    }

    /**
     * Verifies that both the post's status & type
     * are currently whitelisted
     *
     * @param  Wordpress_GitHub_Sync_Post $post Post to verify.
     *
     * @return boolean                          True if supported, false if not.
     */
    protected function is_post_supported( Wordpress_GitHub_Sync_Post $post ) {
        if ( wp_is_post_revision( $post->id ) ) {
            error_log(sprintf(__('Post ID %d is not post revision'), $post->id));
            return false;
        }

        // We need to allow trashed posts to be queried, but they are not whitelisted for export.
        if ( ! in_array( $post->status(), $this->get_whitelisted_post_statuses() ) && 'trash' !== $post->status() ) {
            error_log(sprintf(__('Post ID %d has status %s, which is not whitelisted'), $post->id, $post->status()));
            return false;
        }

        if ( ! in_array( $post->type(), $this->get_whitelisted_post_types() ) ) {
            error_log(sprintf(__('Post ID %d has type %s, which is not whitelisted'), $post->id, $post->type()));
            return false;
        }

        // A product_variation with no parent product cannot be written to a
        // products/<parent>/variations/ path, so exporting it would dump an
        // orphan file at the repo root that can never be re-imported. Skip it.
        if ( 'product_variation' === $post->type() && ! $post->get_post_parent_id() ) {
            error_log(sprintf(__('Product variation %d has no parent product; skipping export.'), $post->id));
            return false;
        }

        if ( $post->has_password() ) {
            error_log(sprintf(__('Post ID %d has a password'), $post->id));
            return false;
        }

        return apply_filters( 'wghs_is_post_supported', true, $post );
    }

    /**
     * Retrieves the commit user for a provided display name
     *
     * Searches for a user with provided display name or returns
     * the default user saved in the database.
     *
     * @param string $display_name User display name to search for.
     *
     * @return WP_Error|WP_User
     */
    protected function fetch_commit_user( $display_name ) {
        // If we can't find a user and a default hasn't been set,
        // we're just going to set the revision author to 0.
        $user = false;

        if ( ! empty( $display_name ) ) {
            $search_string = esc_attr( $display_name );
            $query = new WP_User_Query( array(
                'search'         => "{$search_string}",
                'search_columns' => array(
                    'display_name',
                    'user_nicename',
                    'user_login',
                )
            ) );
            $users = $query->get_results();
            $user = empty($users) ? false : $users[0];
        }

        if ( ! $user ) {
            // Use the default user.
            $user = get_user_by( 'id', (int) get_option( 'wghs_default_user' ) );
        }

        if ( ! $user ) {
            return new WP_Error(
                'user_not_found',
                sprintf(
                    __( 'Commit user not found for email %s', 'wordpress-github-sync' ),
                    $email
                )
            );
        }

        return $user;
    }

    // /**
    //  * Sets the author latest revision
    //  * of the provided post ID to the provided user.
    //  *
    //  * @param int $post_id Post ID to update revision author.
    //  * @param int $user_id User ID for revision author.
    //  *
    //  * @return string|WP_Error
    //  */
    // protected function set_revision_author( $post_id, $user_id ) {
    //  $revision = wp_get_post_revisions( $post_id );

    //  if ( ! $revision ) {
    //      $new_revision = wp_save_post_revision( $post_id );

    //      if ( ! $new_revision || is_wp_error( $new_revision ) ) {
    //          return new WP_Error( 'db_error', 'There was a problem saving a new revision.' );
    //      }

    //      // `wp_save_post_revision` returns the ID, whereas `get_post_revision` returns the whole object
    //      // in order to be consistent, let's make sure we have the whole object before continuing.
    //      $revision = get_post( $new_revision );

    //      if ( ! $revision ) {
    //          return new WP_Error( 'db_error', 'There was a problem retrieving the newly recreated revision.' );
    //      }
    //  } else {
    //      $revision = array_shift( $revision );
    //  }

    //  return $this->set_post_author( $revision->ID, $user_id );
    // }

    /**
     * Updates the user ID for the provided post ID.
     *
     * Bypassing triggering any hooks, including creating new revisions.
     *
     * @param int $post_id Post ID to update.
     * @param int $user_id User ID to update to.
     *
     * @return string|WP_Error
     */
    protected function set_post_author( $post_id, $user_id ) {
        global $wpdb;

        $result = $wpdb->update(
            $wpdb->posts,
            array(
                'post_author' => (int) $user_id,
            ),
            array(
                'ID' => (int) $post_id,
            ),
            array( '%d' ),
            array( '%d' )
        );

        if ( false === $result ) {
            return new WP_Error( 'db_error', $wpdb->last_error );
        }

        if ( 0 === $result ) {
            return sprintf(
                __( 'No change for post ID %d.', 'wordpress-github-sync' ),
                $post_id
            );
        }

        clean_post_cache( $post_id );

        return sprintf(
            __( 'Successfully updated post ID %d.', 'wordpress-github-sync' ),
            $post_id
        );
    }

    // *
    //  * Update the provided post's blob sha.
    //  *
    //  * @param Wordpress_GitHub_Sync_Post $post Post to update.
    //  * @param string                     $sha Sha to update to.
    //  *
    //  * @return bool|int

    // public function set_post_sha( $post, $sha ) {
    //  return update_post_meta( $post->id, '_wghs_sha', $sha );
    // }
}
