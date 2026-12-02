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
