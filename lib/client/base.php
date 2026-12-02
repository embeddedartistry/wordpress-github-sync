<?php
/**
 * Base API client class.
 * @package Wordpress_GitHub_Sync
 */

/**
 * Class Wordpress_GitHub_Sync_Base_Client
 */
class Wordpress_GitHub_Sync_Base_Client {

    const HOST_OPTION_KEY   = 'wghs_host';
    const TOKEN_OPTION_KEY  = 'wghs_oauth_token';
    const REPO_OPTION_KEY   = 'wghs_repository';
    const BRANCH_OPTION_KEY = 'wghs_branch';

    /**
     * Application container.
     *
     * @var Wordpress_GitHub_Sync
     */
    protected $app;

    /**
     * Instantiates a new Api object.
     *
     * @param Wordpress_GitHub_Sync $app Application container.
     */
    public function __construct( Wordpress_GitHub_Sync $app ) {
        $this->app = $app;
    }

    /**
     * Retries allowed after the first attempt for a transient failure.
     */
    const MAX_RETRIES = 3;

    /**
     * Longest wait for a rate-limit reset in CLI/cron before giving up (seconds).
     */
    const MAX_RATE_LIMIT_WAIT = 900;

    /**
     * Minimum spacing between write requests in CLI/cron (seconds).
     *
     * GitHub asks bulk clients to pause about a second between
     * content-creating requests to stay clear of the secondary rate limit.
     */
    const WRITE_SPACING = 1.0;

    /**
     * HTTP timeout per request (seconds). WordPress defaults to 5, which a
     * large Contents API PUT can exceed.
     */
    const TIMEOUT = 20;

    /**
     * microtime() of the last write request, shared across client instances.
     *
     * @var float
     */
    protected static $last_write = 0.0;

    /**
     * Generic GitHub API interface and response handler
     *
     * Transient failures -- transport errors, 5xx, and rate limits -- are
     * retried with backoff. Long waits (rate-limit resets) only happen in
     * WP-CLI or cron; an interactive request (e.g. saving a post in wp-admin)
     * fails fast with an error naming when to retry.
     *
     * @param string $method HTTP method.
     * @param string $endpoint API endpoint.
     * @param array  $body Request body.
     *
     * @return stdClass|WP_Error
     */
    protected function call( $method, $endpoint, $body = array() ) {
        if ( is_wp_error( $error = $this->can_call() ) ) {
            /*　@var WP_Error $error */
            return $error;
        }

        $args = array(
            'method'  => $method,
            'timeout' => self::TIMEOUT,
            'headers' => array(
                'Authorization' => 'token ' . $this->oauth_token(),
            ),
        );

        if ( 'GET' !== $method ) {
            $args['body'] = json_encode( $body );
        }

        $background = $this->is_background();
        $attempt    = 0;

        while ( true ) {
            if ( 'GET' !== $method && $background ) {
                $this->pace_writes();
            }

            $response = wp_remote_request( $endpoint, $args );

            if ( 'GET' !== $method ) {
                self::$last_write = microtime( true );
            }

            $wait   = null;
            $reason = '';

            if ( is_wp_error( $response ) ) {
                $reason = $response->get_error_message();
                $status = 0;
                $data   = null;
                $wait   = $this->backoff( $attempt );
            } else {
                $data   = json_decode( wp_remote_retrieve_body( $response ) );
                $status = (int) wp_remote_retrieve_response_code( $response );

                if ( $status >= 200 && $status < 400 ) {
                    return $data;
                }

                $message = ( $data && isset( $data->message ) ) ? $data->message : 'Unknown error';

                if ( $this->is_rate_limited( $status, $response, $message ) ) {
                    $wait = $this->rate_limit_wait( $response, $attempt );

                    if ( ! $background || $wait > self::MAX_RATE_LIMIT_WAIT ) {
                        return $this->rate_limit_error( $method, $endpoint, $message, $status, $wait );
                    }

                    $reason = $message;
                } elseif ( $status >= 500 ) {
                    $reason = $message;
                    $wait   = $this->backoff( $attempt );
                } else {
                    return $this->request_error( $method, $endpoint, $message, $status );
                }
            }

            // Interactive requests get one quick retry for transient errors.
            $max_retries = $background ? self::MAX_RETRIES : 1;
            if ( $attempt >= $max_retries ) {
                return $this->request_error( $method, $endpoint, $reason ? $reason : 'Unknown error', $status );
            }

            $attempt++;
            $wait = max( 1, (int) ceil( $wait ) );

            Wordpress_GitHub_Sync::write_log(
                sprintf(
                    __( 'GitHub %s %s failed (%s; status %d). Retrying in %ds (attempt %d of %d).', 'wordpress-github-sync' ),
                    $method, $endpoint, $reason, $status, $wait, $attempt, $max_retries
                )
            );

            sleep( $wait );
        }
    }

    /**
     * Whether this request may block for long waits (WP-CLI or cron).
     *
     * @return bool
     */
    protected function is_background() {
        return ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() );
    }

    /**
     * Sleeps as needed to keep write requests WRITE_SPACING apart.
     */
    protected function pace_writes() {
        $elapsed = microtime( true ) - self::$last_write;
        if ( self::$last_write && $elapsed < self::WRITE_SPACING ) {
            usleep( (int) ( ( self::WRITE_SPACING - $elapsed ) * 1000000 ) );
        }
    }

    /**
     * Exponential backoff: 1s, 2s, 4s, ...
     *
     * @param int $attempt Zero-based retry count.
     *
     * @return int Seconds.
     */
    protected function backoff( $attempt ) {
        return (int) pow( 2, $attempt );
    }

    /**
     * Whether a failed response is a primary or secondary rate limit.
     *
     * GitHub signals both with 403 or 429; a plain 403 (bad permissions)
     * carries neither an exhausted quota, a Retry-After, nor a rate-limit
     * message.
     *
     * @param int            $status
     * @param array          $response
     * @param string         $message
     *
     * @return bool
     */
    protected function is_rate_limited( $status, $response, $message ) {
        if ( 429 === $status ) {
            return true;
        }

        if ( 403 !== $status ) {
            return false;
        }

        return '0' === (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' )
            || '' !== (string) wp_remote_retrieve_header( $response, 'retry-after' )
            || false !== stripos( $message, 'rate limit' );
    }

    /**
     * Seconds to wait before retrying a rate-limited request.
     *
     * Retry-After wins; otherwise an exhausted primary quota waits for
     * x-ratelimit-reset; otherwise (a secondary limit with no hint) GitHub
     * recommends waiting at least a minute, growing on each retry.
     *
     * @param array $response
     * @param int   $attempt
     *
     * @return int Seconds.
     */
    protected function rate_limit_wait( $response, $attempt ) {
        $retry_after = wp_remote_retrieve_header( $response, 'retry-after' );
        if ( '' !== (string) $retry_after && is_numeric( $retry_after ) ) {
            return (int) $retry_after;
        }

        if ( '0' === (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) ) {
            $reset = (int) wp_remote_retrieve_header( $response, 'x-ratelimit-reset' );
            if ( $reset ) {
                return max( 1, $reset - time() + 1 );
            }
        }

        return 60 * (int) pow( 2, $attempt );
    }

    /**
     * Builds the error for a rate limit we will not wait out.
     *
     * @return WP_Error
     */
    protected function rate_limit_error( $method, $endpoint, $message, $status, $wait ) {
        return new WP_Error(
            'github_rate_limited',
            sprintf(
                __( 'Method %s to endpoint %s was rate limited by GitHub: %s; status: %d. Retry after %s.', 'wordpress-github-sync' ),
                $method,
                $endpoint,
                $message,
                $status,
                wp_date( 'Y-m-d H:i:s T', time() + (int) $wait )
            )
        );
    }

    /**
     * Builds the error for a failed request.
     *
     * @return WP_Error
     */
    protected function request_error( $method, $endpoint, $message, $status ) {
        return new WP_Error(
            $status ? (string) $status : 'http_request_failed',
            sprintf(
                __( 'Method %s to endpoint %s failed with error: %s; status: %d', 'wordpress-github-sync' ),
                $method,
                $endpoint,
                $message,
                $status
            )
        );
    }

    /**
     * Validates whether the Api object can make a call.
     *
     * @return true|WP_Error
     */
    protected function can_call() {
        if ( ! $this->oauth_token() ) {
            return new WP_Error(
                'missing_token',
                __( 'Wordpress-GitHub Sync needs an auth token. Please update your settings.', 'wordpress-github-sync' )
            );
        }

        $repo = $this->repository();

        if ( ! $repo ) {
            return new WP_Error(
                'missing_repository',
                __( 'Wordpress-GitHub Sync needs a repository. Please update your settings.', 'wordpress-github-sync' )
            );
        }

        $parts = explode( '/', $repo );

        if ( 2 !== count( $parts ) ) {
            return new WP_Error(
                'malformed_repository',
                __( 'Wordpress-GitHub Sync needs a properly formed repository. Please update your settings.', 'wordpress-github-sync' )
            );
        }

        return true;
    }

    /**
     * Returns the repository to sync with
     *
     * @return string
     */
    public function repository() {
        return (string) get_option( self::REPO_OPTION_KEY );
    }

    /**
     * Returns the user's oauth token
     *
     * @return string
     */
    public function oauth_token() {
        return (string) get_option( self::TOKEN_OPTION_KEY );
    }

    /**
     * Returns the GitHub host to sync with (for GitHub Enterprise support)
     */
    public function api_base() {
        return get_option( self::HOST_OPTION_KEY );
    }

    public function branch() {
        $branch = get_option( self::BRANCH_OPTION_KEY );
        return $branch ? $branch : 'master';
    }

    /**
     * API endpoint for the master branch reference
     */
    public function reference_endpoint() {
        $url = $this->api_base() . '/repos/';
        $url = $url . $this->repository() . '/git/refs/heads/' . $this->branch();

        return $url;
    }

    /**
     * Api to get and create commits
     */
    public function commit_endpoint() {
        $url = $this->api_base() . '/repos/';
        $url = $url . $this->repository() . '/git/commits';

        return $url;
    }

    /**
     * Api to compare commits
     */
    public function compare_endpoint() {
        $url = $this->api_base() . '/repos/';
        $url = $url . $this->repository() . '/compare';

        return $url;
    }

    /**
     * Api to get and create trees
     */
    public function tree_endpoint() {
        $url = $this->api_base() . '/repos/';
        $url = $url . $this->repository() . '/git/trees';

        return $url;
    }

    /**
     * Builds the proper blob API endpoint for a given post
     *
     * Returns String the relative API call path
     */
    public function blob_endpoint() {
        $url = $this->api_base() . '/repos/';
        $url = $url . $this->repository() . '/git/blobs';

        return $url;
    }

    /**
     * Builds the proper content API endpoint for a given post
     *
     * Returns String the relative API call path
     */
    public function content_endpoint( $path = false ) {
        $url = $this->api_base() . '/repos/';
        $url = $url . $this->repository() . '/contents';

        if ( ! empty($path) ) {
            $url .= '/' . $path;
        }

        return $url;
    }
}
