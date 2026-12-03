<?php
/**
 * WP_CLI Commands
 * @package Wordpress_GitHub_Sync
 */

/**
 * Class Wordpress_GitHub_Sync_CLI
 */
class Wordpress_GitHub_Sync_CLI extends WP_CLI_Command {

    /**
     * Application container.
     *
     * @var Wordpress_GitHub_Sync
     */
    protected $app;

    /**
     * Grab the Application container on instantiation.
     */
    public function __construct() {
        $this->app = Wordpress_GitHub_Sync::$instance;
    }

    /**
     * Exports an individual post
     * all your posts to GitHub
     *
     * ## OPTIONS
     *
     * <post_id|all>
     * : The post ID to export or 'all' for full site
     *
     * <user_id>
     * : The user ID you'd like to save the commit as
     *
     * ## EXAMPLES
     *
     *     wp wghs export all 1
     *     wp wghs export 1 1
     *
     * @synopsis <post_id|all> <user_id>
     *
     * @param array $args Command arguments.
     */
    public function export( $args ) {
        list( $post_id, $user_id ) = $args;

        if ( ! is_numeric( $user_id ) ) {
            WP_CLI::error( __( 'Invalid user ID', 'wordpress-github-sync' ) );
        }


        if( $user_id == 0 )
        {
            wp_set_current_user( get_option( 'wghs_default_user' ) );
        }
        else
        {
            wp_set_current_user( $user_id );
        }

        if ( 'all' === $post_id ) {
            WP_CLI::line( __( 'Starting full export to GitHub.', 'wordpress-github-sync' ) );
            $this->app->controller()->export_all();
        } elseif ( is_numeric( $post_id ) ) {
            WP_CLI::line(
                sprintf(
                    __( 'Exporting post ID to GitHub: %d', 'wordpress-github-sync' ),
                    $post_id
                )
            );
            $this->app->controller()->export_post( (int) $post_id );
        } else {
            WP_CLI::error( __( 'Invalid post ID', 'wordpress-github-sync' ) );
        }
    }

    /**
     * Imports the post in your GitHub repo
     * into your WordPress blog
     *
     * ## OPTIONS
     *
     * <user_id>
     * : The user ID you'd like to save the commit as
     *
     * ## EXAMPLES
     *
     *     wp wghs import 1
     *
     * @synopsis <user_id>
     *
     * @param array $args Command arguments.
     */
    public function import( $args ) {
        list( $user_id ) = $args;

        if ( ! is_numeric( $user_id ) ) {
            WP_CLI::error( __( 'Invalid user ID', 'wordpress-github-sync' ) );
        }

        update_option( '_wghs_export_user_id', (int) $user_id );

        WP_CLI::line( __( 'Starting import from GitHub.', 'wordpress-github-sync' ) );

        $this->app->controller()->import_master();
    }

    /**
     * Fetches the provided sha or the repository's
     * master branch and caches it.
     *
     * ## OPTIONS
     *
     * <user_id>
     * : The user ID you'd like to save the commit as
     *
     * ## EXAMPLES
     *
     *     wp wghs prime --branch=master
     *     wp wghs prime --sha=<commit_sha>
     *
     * @synopsis [--sha=<commit_sha>] [--branch]
     *
     * @param array $args Command arguments.
     * @param array $assoc_args Command associated arguments.
     */
    /**
     * Rebuilds media-index.json from the entire WordPress media library
     * and pushes it to GitHub. Use this on first run to seed the index.
     *
     * ## EXAMPLES
     *
     *     wp wghs media_index_rebuild
     *
     * @subcommand media_index_rebuild
     */
    public function media_index_rebuild( $args, $assoc_args ) {
        WP_CLI::line( __( 'Rebuilding media index from full library.', 'wordpress-github-sync' ) );

        wp_set_current_user( (int) get_option( 'wghs_default_user' ) );

        $result = $this->app->media_index()->flush();

        if ( is_wp_error( $result ) ) {
            WP_CLI::error( $result->get_error_message() );
        }

        WP_CLI::success( __( 'Media index pushed to GitHub.', 'wordpress-github-sync' ) );
    }

    /**
     * Exports every widget instance to widgets/<sidebar-id>/<widget-id>.md
     * and deletes files for widgets that no longer exist or have moved. Use
     * this on first run to seed widgets/.
     *
     * ## OPTIONS
     *
     * [--force]
     * : Compare every file against GitHub, not only those changed since the
     * last export.
     *
     * ## EXAMPLES
     *
     *     wp wghs widgets_export
     *     wp wghs widgets_export --force
     *
     * @subcommand widgets_export
     */
    public function widgets_export( $args, $assoc_args ) {
        wp_set_current_user( (int) get_option( 'wghs_default_user' ) );

        if ( isset( $assoc_args['force'] ) ) {
            $this->app->widgets()->reset_state();
        }

        $count = count( $this->app->widgets()->build_files() );
        WP_CLI::line( sprintf( __( 'Exporting %d widgets.', 'wordpress-github-sync' ), $count ) );

        $result = $this->app->widgets()->flush();

        if ( is_wp_error( $result ) ) {
            WP_CLI::error( $result->get_error_message() );
        }

        WP_CLI::success( __( 'Widgets exported to GitHub.', 'wordpress-github-sync' ) );
    }

    public function prime( $args, $assoc_args ) {
        if ( isset( $assoc_args['branch'] ) ) {
            WP_CLI::line( __( 'Starting branch import.', 'wordpress-github-sync' ) );

            $commit = $this->app->api()->fetch()->master();

            if ( is_wp_error( $commit ) ) {
                WP_CLI::error(
                    sprintf(
                        __( 'Failed to import and cache branch with error: %s', 'wordpress-github-sync' ),
                        $commit->get_error_message()
                    )
                );
            } else {
                WP_CLI::success(
                    sprintf(
                        __( 'Successfully imported and cached commit %s from branch.', 'wordpress-github-sync' ),
                        $commit->sha()
                    )
                );
            }
        } else if ( isset( $assoc_args['sha'] ) ) {
            WP_CLI::line( 'Starting sha import.' );

            $commit = $this->app->api()->fetch()->commit( $assoc_args['sha'] );

            WP_CLI::success(
                sprintf(
                    __( 'Successfully imported and cached commit %s.', 'wordpress-github-sync' ),
                    $commit->sha()
                )
            );
        } else {
            WP_CLI::error( 'Invalid fetch.' );
        }
    }
}
