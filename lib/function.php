<?php


/**
 * Append error
 * @param  mixed|WP_Error $error
 * @param  WP_Error   $error2
 * @return WP_Error
 */
function wghs_append_error( $error, $error2 ) {
    if ( is_wp_error( $error ) ) {
        $error->add( $error2->get_error_code(), $error2->get_error_message() );
    }
    return $error2;
}

/**
 * Test is equal front matter of post and blob
 * @param  Wordpress_GitHub_Sync_Post $post
 * @param  Wordpress_GitHub_Sync_Blob $blob
 * @return bool
 */
function wghs_equal_front_matter( $post, $blob ) {
    $str1 = $post->front_matter();
    $str2 = $blob->front_matter();
    return trim($str1) === trim($str2);
}

function wghs_equal_path( $post, $blob ) {
    $str1 = $post->github_path();
    $str2 = $blob->path();
    return trim($str1) === trim($str2);
}

/**
 * Check is dont export wordpress content
 * @return bool
 */
function wghs_is_dont_export_content() {
    return 'yes' === get_option( 'wghs_dont_export_content' );
}

/**
 * Calc git sha
 * https://git-scm.com/book/en/v2/Git-Internals-Git-Objects#_object_storage
 * @param  string $content
 * @return string
 */
function wghs_git_sha( $content ) {
    // $header = "blob $len\0"
    // sha1($header . $content)
    $len = strlen( $content );
    return sha1( "blob $len\0$content" );
}

/**
 * Whether a post type's content is exported/imported verbatim, with no
 * Markdown conversion in either direction.
 *
 * Reusable blocks (wp_block) hold raw block markup whose
 * <!-- wp:... {json} --> delimiters must survive a round trip byte-for-byte.
 *
 * @param  string $post_type
 * @return bool
 */
function wghs_is_raw_content_type( $post_type ) {
    $types = apply_filters( 'wghs_raw_content_post_types', array( 'wp_block' ) );
    return in_array( $post_type, $types, true );
}

/**
 * Testimonial fields (keys of sp_tpro_meta_options) that are never exported
 * to the repository, and are ignored on import.
 *
 * These are a reviewer's private contact details and form bookkeeping; the
 * stored values are preserved when a testimonial is imported.
 *
 * @return string[]
 */
function wghs_testimonial_private_fields() {
    return apply_filters(
        'wghs_testimonial_private_fields',
        array( 'tpro_email', 'tpro_phone', 'tpro_client_checkbox', 'tpro_form_id' )
    );
}

/**
 * Sensei module helpers.
 *
 * Sensei narrows module term queries to the current user's own modules when
 * is_admin() is true and the user lacks manage_options. The webhook runs
 * through admin-ajax (is_admin() is true), so for a course whose author is
 * another teacher -- whose modules are separate terms with slugs like
 * "<teacher id>-<name>" -- lookups found nothing or the wrong same-named
 * module. Imported lessons then lost their module and were exported back
 * to the course root without one. These helpers read modules unfiltered.
 */

/**
 * Runs $callback with Sensei's module ownership/name filters removed.
 *
 * @param callable $callback
 *
 * @return mixed The callback's return value.
 */
function wghs_without_sensei_module_filters( $callback ) {
    $filters = array();
    if ( function_exists( 'Sensei' ) && isset( Sensei()->modules ) ) {
        $modules = Sensei()->modules;
        $filters = array(
            array( 'get_terms', array( $modules, 'filter_module_terms' ), 20, 3 ),
            array( 'get_terms', array( $modules, 'append_teacher_name_to_module' ), 70, 3 ),
            array( 'get_object_terms', array( $modules, 'filter_course_selected_terms' ), 20, 3 ),
        );
    }

    $removed = array();
    foreach ( $filters as $filter ) {
        if ( false !== has_filter( $filter[0], $filter[1] ) ) {
            remove_filter( $filter[0], $filter[1], $filter[2] );
            $removed[] = $filter;
        }
    }

    try {
        return call_user_func( $callback );
    } finally {
        foreach ( $removed as $filter ) {
            add_filter( $filter[0], $filter[1], $filter[2], $filter[3] );
        }
    }
}

/**
 * A module name without the " (Teacher Name)" suffix Sensei shows to admins.
 *
 * @param string $name
 *
 * @return string
 */
function wghs_module_base_name( $name ) {
    $parts = explode( '(', (string) $name );
    return trim( $parts[0] );
}

/**
 * The lesson's module term, ignoring which user is asking.
 *
 * @param int $lesson_id
 *
 * @return WP_Term|null
 */
function wghs_lesson_module( $lesson_id ) {
    return wghs_without_sensei_module_filters( function () use ( $lesson_id ) {
        $terms = wp_get_object_terms( (int) $lesson_id, 'module' );
        if ( is_wp_error( $terms ) || empty( $terms ) ) {
            return null;
        }
        $term = reset( $terms );
        return $term instanceof WP_Term ? $term : null;
    } );
}

/**
 * The module of $course_id whose name (without any teacher suffix) is $name.
 *
 * @param int    $course_id
 * @param string $name
 *
 * @return WP_Term|null
 */
function wghs_course_module_by_name( $course_id, $name ) {
    $wanted = strtolower( wghs_module_base_name( $name ) );
    return wghs_without_sensei_module_filters( function () use ( $course_id, $wanted ) {
        $terms = wp_get_object_terms( (int) $course_id, 'module' );
        if ( is_wp_error( $terms ) ) {
            return null;
        }
        foreach ( $terms as $term ) {
            if ( $term instanceof WP_Term && strtolower( wghs_module_base_name( $term->name ) ) === $wanted ) {
                return $term;
            }
        }
        return null;
    } );
}
