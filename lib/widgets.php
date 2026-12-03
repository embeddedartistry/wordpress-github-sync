<?php
/**
 * Widget export: one file per widget under widgets/ in the repo.
 *
 * Widgets are not posts. Their settings live in `widget_<id_base>` options
 * and their placement in `sidebars_widgets`, so the post export pipeline
 * cannot see them. This exports every stored widget instance to
 * `widgets/<sidebar-id>/<widget-id>.md`:
 *
 * - Frontmatter: widget id, type (id_base), display name, sidebar, position,
 *   and the widget's remaining settings (title, Jetpack visibility
 *   `conditions`, flags, ...).
 * - Body: the widget's markup, verbatim, for widgets that carry one (Text:
 *   `text`; Custom HTML and block widgets: `content`).
 *
 * Every sidebar key in `sidebars_widgets` gets a folder, whether or not the
 * theme registers it: `wp_inactive_widgets/`, `orphaned_widgets_N/`, and
 * Content Aware Sidebars' `ca-sidebar-N/` included. Instances stored in a
 * `widget_*` option but placed in no sidebar go to `unassigned/`.
 *
 * Export only: widgets/ is not in the importable prefixes, so edits made on
 * GitHub are not pulled back into WordPress. A file whose widget is deleted
 * or moved is removed from (or moved within) the repo.
 *
 * Like the media index, any change marks the set dirty and the push happens
 * once, on shutdown, so a batch of widget saves in one request is one pass.
 *
 * @package Wordpress_GitHub_Sync
 */

/**
 * Class Wordpress_GitHub_Sync_Widgets
 */
class Wordpress_GitHub_Sync_Widgets {

    const DIR = 'widgets';

    /**
     * Option holding path => blob sha of every widget file last pushed.
     */
    const STATE_OPTION = '_wghs_widget_shas';

    /**
     * Application container.
     *
     * @var Wordpress_GitHub_Sync
     */
    protected $app;

    /**
     * Whether a flush has been scheduled for this request.
     *
     * @var bool
     */
    protected $dirty = false;

    public function __construct( Wordpress_GitHub_Sync $app ) {
        $this->app = $app;
    }

    /**
     * Marks widgets dirty when a widget or sidebar option changes.
     *
     * Hooked to added_option and updated_option.
     *
     * @param string $option Option name.
     */
    public function option_changed( $option ) {
        if ( 'sidebars_widgets' === $option || 0 === strpos( $option, 'widget_' ) ) {
            $this->mark_dirty();
        }
    }

    /**
     * Marks widgets dirty for this request and registers a shutdown flush.
     */
    public function mark_dirty() {
        if ( $this->dirty ) {
            return;
        }
        $this->dirty = true;
        add_action( 'shutdown', array( $this, 'flush' ), 100 );
    }

    /**
     * Pushes every changed widget file and deletes files for widgets that
     * are gone. Unchanged files make no API calls.
     *
     * @return true|WP_Error True, or the first error (the rest are logged).
     */
    public function flush() {
        $files = $this->build_files();
        $state = get_option( self::STATE_OPTION, array() );
        if ( ! is_array( $state ) ) {
            $state = array();
        }

        $first_error = null;

        foreach ( $files as $path => $content ) {
            $sha = wghs_git_sha( $content );
            if ( isset( $state[ $path ] ) && $state[ $path ] === $sha ) {
                continue;
            }

            $result = $this->push( $path, $content );
            if ( is_wp_error( $result ) ) {
                $this->log_error( $path, $result );
                $first_error = $first_error ? $first_error : $result;
                continue;
            }

            $state[ $path ] = $sha;
        }

        foreach ( array_keys( $state ) as $path ) {
            if ( isset( $files[ $path ] ) ) {
                continue;
            }

            $result = $this->remove( $path );
            if ( is_wp_error( $result ) ) {
                $this->log_error( $path, $result );
                $first_error = $first_error ? $first_error : $result;
                continue;
            }

            unset( $state[ $path ] );
        }

        ksort( $state );
        update_option( self::STATE_OPTION, $state, false );

        return $first_error ? $first_error : true;
    }

    /**
     * Forgets what was last pushed, so the next flush compares every file
     * against GitHub instead of skipping ones it believes are current.
     *
     * Keeps the paths: they are how flush() knows which files to delete
     * once their widgets are gone or have moved.
     */
    public function reset_state() {
        $state = get_option( self::STATE_OPTION, array() );
        if ( ! is_array( $state ) ) {
            $state = array();
        }

        update_option( self::STATE_OPTION, array_fill_keys( array_keys( $state ), '' ), false );
    }

    /**
     * Renders the file for every stored widget instance.
     *
     * @return array path => file content.
     */
    public function build_files() {
        global $wp_registered_sidebars;

        $sidebars = wp_get_sidebars_widgets();
        $files    = array();
        $placed   = array();

        foreach ( $sidebars as $sidebar_id => $widget_ids ) {
            if ( ! is_array( $widget_ids ) ) {
                // e.g. array_version.
                continue;
            }

            if ( isset( $wp_registered_sidebars[ $sidebar_id ]['name'] ) ) {
                $sidebar_name = $wp_registered_sidebars[ $sidebar_id ]['name'];
            } elseif ( 'wp_inactive_widgets' === $sidebar_id ) {
                $sidebar_name = 'Inactive widgets';
            } else {
                $sidebar_name = '';
            }

            foreach ( array_values( $widget_ids ) as $position => $widget_id ) {
                $placed[ $widget_id ] = true;
                $file = $this->render( $widget_id, $sidebar_id, $sidebar_name, $position );
                if ( null !== $file ) {
                    $files[ $this->path( $sidebar_id, $widget_id ) ] = $file;
                }
            }
        }

        foreach ( $this->stored_widget_ids() as $widget_id ) {
            if ( isset( $placed[ $widget_id ] ) ) {
                continue;
            }
            $file = $this->render( $widget_id, '', '', null );
            if ( null !== $file ) {
                $files[ $this->path( 'unassigned', $widget_id ) ] = $file;
            }
        }

        ksort( $files );
        return $files;
    }

    /**
     * Repo path for a widget's file.
     *
     * @param string $folder    Sidebar id, or "unassigned".
     * @param string $widget_id
     *
     * @return string
     */
    protected function path( $folder, $widget_id ) {
        return self::DIR . '/' . sanitize_file_name( $folder ) . '/' . sanitize_file_name( $widget_id ) . '.md';
    }

    /**
     * Ids of every widget instance stored in a `widget_*` option, including
     * those of widget types no active plugin registers any more.
     *
     * @return string[]
     */
    protected function stored_widget_ids() {
        global $wpdb;

        $names = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'widget\\_%'"
        );

        $ids = array();
        foreach ( (array) $names as $name ) {
            $id_base   = substr( $name, strlen( 'widget_' ) );
            $instances = get_option( $name );
            if ( '' === $id_base || ! is_array( $instances ) ) {
                continue;
            }
            foreach ( $instances as $number => $instance ) {
                // Skip _multiwidget and anything that is not an instance.
                if ( is_int( $number ) && is_array( $instance ) ) {
                    $ids[] = $id_base . '-' . $number;
                }
            }
        }

        return $ids;
    }

    /**
     * Renders one widget as frontmatter plus body.
     *
     * @param string $widget_id    e.g. text-3, custom_html-2, block-7.
     * @param string $sidebar_id   Empty for an instance in no sidebar.
     * @param string $sidebar_name
     * @param int|null $position   Zero-based order within the sidebar.
     *
     * @return string|null Null if the widget's settings cannot be found.
     */
    protected function render( $widget_id, $sidebar_id, $sidebar_name, $position ) {
        global $wp_registered_widgets;

        if ( ! preg_match( '/^(.+)-(\d+)$/', $widget_id, $m ) ) {
            // A single-instance widget with no stored settings to export.
            return null;
        }

        list( , $id_base, $number ) = $m;

        $instances = get_option( 'widget_' . $id_base );
        if ( ! is_array( $instances ) || ! isset( $instances[ $number ] ) || ! is_array( $instances[ $number ] ) ) {
            return null;
        }

        $settings = $instances[ $number ];

        $body_key = $this->body_key( $id_base );
        $body     = '';
        if ( $body_key && isset( $settings[ $body_key ] ) && is_string( $settings[ $body_key ] ) ) {
            $body = $settings[ $body_key ];
            unset( $settings[ $body_key ] );
        }

        $meta = array(
            'id'       => $widget_id,
            'type'     => $id_base,
        );

        if ( isset( $wp_registered_widgets[ $widget_id ]['name'] ) ) {
            $meta['name'] = wp_strip_all_tags( $wp_registered_widgets[ $widget_id ]['name'] );
        }

        if ( '' !== $sidebar_id ) {
            $meta['sidebar'] = $sidebar_id;
            if ( $sidebar_name ) {
                $meta['sidebar_name'] = wp_strip_all_tags( $sidebar_name );
            }
            $meta['position'] = $position;
        }

        if ( isset( $settings['title'] ) ) {
            $meta['title'] = $settings['title'];
            unset( $settings['title'] );
        }

        if ( ! empty( $settings ) ) {
            ksort( $settings );
            $meta['settings'] = $settings;
        }

        $meta = apply_filters( 'wghs_widget_meta', $meta, $widget_id, $instances[ $number ] );

        $content = "---\n" . spyc_dump( $meta ) . "---\n";
        if ( '' !== $body ) {
            $content .= rtrim( $body ) . "\n";
        }

        return $content;
    }

    /**
     * Which setting holds a widget type's markup, written as the file body.
     *
     * @param string $id_base
     *
     * @return string|null
     */
    protected function body_key( $id_base ) {
        $keys = apply_filters( 'wghs_widget_body_keys', array(
            'text'        => 'text',
            'custom_html' => 'content',
            'block'       => 'content',
        ) );

        return isset( $keys[ $id_base ] ) ? $keys[ $id_base ] : null;
    }

    /**
     * Creates or updates one file, using its live sha so edits made on
     * GitHub directly do not cause a 409.
     *
     * @param string $path
     * @param string $content
     *
     * @return true|WP_Error
     */
    protected function push( $path, $content ) {
        $api = $this->app->api();

        $remote_sha = $api->fetch()->remote_sha( $path );
        $exists     = is_string( $remote_sha );

        if ( $exists && wghs_git_sha( $content ) === $remote_sha ) {
            return true;
        }

        $data = new stdClass;
        $data->path    = $path;
        $data->content = $content;
        $data->sha     = $exists ? $remote_sha : '';
        $blob = new Wordpress_GitHub_Sync_Blob( $data );

        $verb    = $exists ? 'Update' : 'Create';
        $message = sprintf( '%s %s from %s', $verb, $path, site_url() ) . $this->commit_msg_tag();

        $result = $exists
            ? $api->persist()->update_file( $blob, $message )
            : $api->persist()->create_file( $blob, $message );

        return is_wp_error( $result ) ? $result : true;
    }

    /**
     * Deletes the file for a widget that is no longer active.
     *
     * @param string $path
     *
     * @return true|WP_Error
     */
    protected function remove( $path ) {
        $api = $this->app->api();

        $sha = $api->fetch()->remote_sha( $path );
        if ( is_wp_error( $sha ) ) {
            // Already gone from the repo.
            return true;
        }

        $message = sprintf( 'Deleting %s via %s', $path, site_url() ) . $this->commit_msg_tag();
        $result  = $api->persist()->delete_file( $path, $sha, $message );

        return is_wp_error( $result ) ? $result : true;
    }

    /**
     * Same tag the post export appends, so the webhook skips our commits.
     *
     * @return string
     */
    protected function commit_msg_tag() {
        $tag = apply_filters( 'wghs_commit_msg_tag', 'wghs' );
        return $tag ? ' - ' . $tag : '';
    }

    /**
     * @param string   $path
     * @param WP_Error $error
     */
    protected function log_error( $path, WP_Error $error ) {
        $message = sprintf( '[wghs] widget export of %s failed: %s', $path, $error->get_error_message() );
        Wordpress_GitHub_Sync::write_log( $message );
        if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
            error_log( $message );
        }
    }
}
