<?php
/** First-run assistant. Exports only after an explicit download action. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

final class EIM_Setup {
    const PAGE = 'eim-setup';
    const STATUS = 'eim_setup_status';

    private $screen_hook = '';

    public function __construct() {
        add_action( 'admin_menu', [ $this, 'menu' ], 20 );
        add_action( 'admin_init', [ $this, 'maybe_redirect' ], 20 );
        add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
        add_action( 'admin_post_eim_setup_step', [ $this, 'submit' ] );
    }

    public static function activate( $network_wide = false ) {
        // The existing activation routine must still run, including its cleanup schedule.
        $fresh = false === get_option( EIM_INSTALLED_AT_OPTION, false );
        EIM_Importer::activate_plugin();
        if ( ! $fresh || $network_wide || false !== get_option( self::STATUS, false ) ) { return; }
        add_option( self::STATUS, 'pending', '', false );
        // Mark the activating user's next normal admin page. Bulk activation is not interrupted.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Core authorized activation; this only controls navigation.
        $bulk = isset( $_REQUEST['checked'] ) || ( isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) && 'activate-selected' === sanitize_key( wp_unslash( $_REQUEST['action'] ) ) );
        if ( ! $bulk && ! is_network_admin() && is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) && eim_current_user_can_manage() ) {
            set_transient( self::key( 'redirect' ), 1, 15 * MINUTE_IN_SECONDS );
        }
    }

    private static function key( $suffix ) { return 'eim_setup_' . $suffix . '_' . get_current_user_id(); }
    public static function url() { return admin_url( 'admin.php?page=' . self::PAGE ); }
    private static function main_url() { return admin_url( 'admin.php?page=' . EIM_ADMIN_PAGE_SLUG ); }

    private function request_method() {
        return isset( $_SERVER['REQUEST_METHOD'] ) && is_string( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
    }

    public function maybe_redirect() {
        global $pagenow;
        if ( ! eim_current_user_can_manage() || is_network_admin() || wp_doing_ajax() || ( defined( 'WP_CLI' ) && WP_CLI ) || 'GET' !== $this->request_method() || 'pending' !== get_option( self::STATUS ) ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation to the setup screen.
        $page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
        if ( self::PAGE === $page ) { delete_transient( self::key( 'redirect' ) ); return; }
        $first_visit = EIM_ADMIN_PAGE_SLUG === $page;
        $after_activation = in_array( $pagenow, [ 'plugins.php', 'index.php' ], true ) && get_transient( self::key( 'redirect' ) );
        if ( ! $first_visit && ! $after_activation ) { return; }
        delete_transient( self::key( 'redirect' ) );
        wp_safe_redirect( self::url() );
        exit;
    }

    public function menu() {
        $this->screen_hook = add_submenu_page( EIM_ADMIN_PAGE_SLUG, __( 'Setup wizard', 'calliope-media-import-export' ), __( 'Setup wizard', 'calliope-media-import-export' ), eim_get_required_capability(), self::PAGE, [ $this, 'render' ], 0 );
    }
    public function assets( $hook ) {
        if ( ! $this->screen_hook || $hook !== $this->screen_hook || ! eim_current_user_can_manage() ) { return; }
        wp_enqueue_style( 'eim-setup', EIM_URL . 'assets/css/setup.css', [], EIM_VERSION );
        wp_enqueue_script( 'eim-format-filters', EIM_URL . 'assets/js/format-filters.js', [], EIM_VERSION, true );
    }
    public static function is_import_screen() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only asset routing.
        if ( isset( $_GET['eim_docs'] ) || ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) || self::PAGE !== sanitize_key( wp_unslash( $_GET['page'] ) ) || ! eim_current_user_can_manage() ) { return false; }
        $s = get_transient( self::key( 'state' ) );
        if ( ! is_array( $s ) ) { return false; }
        return 'import' === $s['route'] && ( 5 === (int) $s['step'] || ( 4 === (int) $s['step'] && eim_is_pro_active() ) );
    }
    private function state() {
        $state = get_transient( self::key( 'state' ) );
        $state = is_array( $state ) ? $state : [];
        // Retire the old exploration route without losing real workflows.
        if ( 'explore' === ( $state['goal'] ?? '' ) || 'explore' === ( $state['route'] ?? '' ) ) { $state = []; }
        return wp_parse_args( $state, [ 'step' => 1, 'goal' => 'export', 'route' => 'export', 'source' => 'remote', 'media' => 'all', 'formats' => [], 'attachment' => 'all', 'start_date' => '', 'end_date' => '', 'batch' => '10', 'scan' => [] ] );
    }
    private function save( $state ) { set_transient( self::key( 'state' ), $state, DAY_IN_SECONDS ); }
    private function choice( $key, $allowed, $fallback ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Called only by submit() after capability and nonce verification.
        $value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_key( wp_unslash( $_POST[ $key ] ) ) : '';
        return in_array( $value, $allowed, true ) ? $value : $fallback;
    }
    public function submit() {
        if ( ! eim_current_user_can_manage() ) { wp_die( esc_html__( 'You do not have sufficient permissions.', 'calliope-media-import-export' ), '', [ 'response' => 403 ] ); }
        if ( 'POST' !== $this->request_method() ) { wp_die( esc_html__( 'You do not have sufficient permissions.', 'calliope-media-import-export' ), '', [ 'response' => 405 ] ); }
        check_admin_referer( 'eim_setup_step' );
        $state = $this->state();
        $step = max( 1, min( 5, (int) $state['step'] ) );
        $action = $this->choice( 'eim_intent', [ 'next', 'back', 'scan', 'skip', 'finish', 'restart', 'download', 'documentation' ], 'next' );
        if ( 'download' === $action && 5 === $step && 'export' === $state['route'] ) {
            $exporter = eim_get_service( 'exporter' );
            if ( ! $exporter instanceof EIM_Exporter ) { wp_die( esc_html__( 'Export is temporarily unavailable.', 'calliope-media-import-export' ) ); }
            $exporter->download_csv( $exporter->normalize_export_context( [
                'media_type' => $state['media'], 'file_formats' => $state['formats'], 'eim_dynamic_formats' => 1,
                'attachment_filter' => $state['attachment'], 'start_date' => $state['start_date'], 'end_date' => $state['end_date'],
            ] ), add_query_arg( 'eim_setup_empty', '1', self::url() ), static function() {
                update_option( self::STATUS, 'completed', false );
                delete_transient( self::key( 'redirect' ) );
            } );
            exit;
        }
        if ( 'documentation' === $action && 1 === $step ) {
            // A deliberate exit from onboarding, not a fourth workflow.
            if ( 'pending' === get_option( self::STATUS ) ) { update_option( self::STATUS, 'skipped', false ); }
            delete_transient( self::key( 'state' ) );
            delete_transient( self::key( 'redirect' ) );
            delete_transient( self::key( 'prefill' ) );
            wp_safe_redirect( add_query_arg( 'eim_docs', '1', self::url() ) ); exit;
        }
        if ( 'skip' === $action || ( 'finish' === $action && 5 === $step ) ) {
            update_option( self::STATUS, 'skip' === $action ? 'skipped' : 'completed', false );
            delete_transient( self::key( 'state' ) );
            delete_transient( self::key( 'redirect' ) );
            delete_transient( self::key( 'prefill' ) );
            $url = self::main_url();
            if ( 'finish' === $action && in_array( $state['route'], [ 'import', 'export' ], true ) ) {
                set_transient( self::key( 'prefill' ), $state, 5 * MINUTE_IN_SECONDS );
                $url = add_query_arg( 'eim_setup_ready', '1', $url ) . '#eim-' . $state['route'] . '-section';
            }
            wp_safe_redirect( $url ); exit;
        }
        if ( 'restart' === $action ) { delete_transient( self::key( 'state' ) ); wp_safe_redirect( self::url() ); exit; }
        if ( 'back' === $action ) {
            $state['step'] = max( 1, $step - 1 );
            if ( 4 === $state['step'] && eim_is_pro_active() ) { $state['step'] = 3; }
        } elseif ( 'scan' === $action && 2 === $step ) {
            $state['scan'] = $this->scan();
            $state['batch'] = $state['scan']['recommended'];
        } elseif ( 'next' === $action && $step < 5 ) {
            if ( 1 === $step ) {
                $state['goal'] = $this->choice( 'eim_goal', [ 'export', 'import', 'migrate' ], 'export' );
                $state['route'] = 'migrate' === $state['goal'] ? 'export' : $state['goal'];
            }
            if ( 3 === $step ) {
                $state['route'] = 'migrate' === $state['goal'] ? $this->choice( 'eim_route', [ 'export', 'import' ], 'export' ) : $state['goal'];
                $state['source'] = $this->choice( 'eim_source', [ 'remote', 'local', 'direct' ], 'remote' );
                $state['media'] = $this->choice( 'eim_media', [ 'all', 'image', 'video', 'audio', 'application' ], 'all' );
                $formats = [];
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked at start of submit().
                if ( isset( $_POST['eim_file_formats'] ) ) {
                    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked at start of submit().
                    $formats = is_array( $_POST['eim_file_formats'] ) ? map_deep( wp_unslash( $_POST['eim_file_formats'] ), 'sanitize_text_field' ) : [ 'invalid/selection' ];
                }
                $state['formats'] = EIM_Config::normalize_export_file_formats( $formats );
                $state['attachment'] = $this->choice( 'eim_attachment_filter', [ 'all', 'unattached', 'post', 'page', 'product' ], 'all' );
                $state['start_date'] = $this->date_choice( 'eim_start_date' );
                $state['end_date'] = $this->date_choice( 'eim_end_date' );
                if ( 'export' === $state['route'] && $state['start_date'] && $state['end_date'] && $state['start_date'] > $state['end_date'] ) {
                    $this->save( $state );
                    wp_safe_redirect( add_query_arg( 'eim_setup_dates', '1', self::url() ) ); exit;
                }
                $state['batch'] = $this->choice( 'eim_batch', [ '10', '25', '50' ], '10' );
            }
            $state['step'] = 3 === $step && eim_is_pro_active() ? 5 : $step + 1;
        }
        if ( 5 === $state['step'] && 'import' === $state['route'] ) {
            update_option( self::STATUS, 'completed', false );
            delete_transient( self::key( 'redirect' ) );
        }
        $this->save( $state );
        wp_safe_redirect( self::url() ); exit;
    }

    private function date_choice( $key ) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked at start of submit().
        $value = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : '';
        if ( ! preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts ) ) { return ''; }
        return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ? $value : '';
    }

    /** One-shot, user-specific form defaults; never persists import/export settings. */
    public static function prefill() {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only consumes temporary preferences, no media operation.
        if ( ! isset( $_GET['eim_setup_ready'] ) || ! eim_current_user_can_manage() ) { return []; }
        $state = get_transient( self::key( 'prefill' ) );
        delete_transient( self::key( 'prefill' ) );
        return is_array( $state ) ? $state : [];
    }

    private function scan() {
        $counts = EIM_Config::detected_format_counts();
        $total = 0; $images = 0; $formats = [];
        foreach ( $counts as $mime => $count ) {
            if ( 'trash' === $mime ) { continue; }
            $total += (int) $count;
            if ( 0 === strpos( $mime, 'image/' ) ) { $images += (int) $count; }
            $formats[ $mime ] = (int) $count;
        }
        arsort( $formats );
        $uploads = wp_get_upload_dir();
        $base = ! empty( $uploads['basedir'] ) ? $uploads['basedir'] : '';
        $root = $base && false === strpos( $base, '://' ) ? realpath( $base ) : false;
        $free = false; $bytes = 0; $measured = 0; $checked = 0;
        if ( $root && is_dir( $root ) ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_disk_free_space, WordPress.PHP.NoSilencedErrors.Discouraged -- Local read-only volume estimate; unavailable on some hosting plans.
            $free = function_exists( 'disk_free_space' ) ? @disk_free_space( $root ) : false;
            $query = new WP_Query( [ 'post_type' => 'attachment', 'post_status' => [ 'inherit', 'publish', 'private', 'draft', 'pending', 'future' ], 'posts_per_page' => 100, 'fields' => 'ids', 'no_found_rows' => true, 'orderby' => 'ID', 'order' => 'DESC', 'ignore_sticky_posts' => true, 'update_post_meta_cache' => false, 'update_post_term_cache' => false ] );
            $start = microtime( true );
            foreach ( $query->posts as $id ) {
                if ( microtime( true ) - $start > 1.5 ) { break; }
                ++$checked;
                $relative = get_post_meta( $id, '_wp_attached_file', true );
                if ( ! is_string( $relative ) || '' === $relative || false !== strpos( $relative, '://' ) || false !== strpos( $relative, "\0" ) ) { continue; }
                $path = path_is_absolute( $relative ) ? $relative : trailingslashit( $root ) . $relative;
                $path = realpath( $path );
                if ( ! $path || 0 !== strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( $root ) ) ) || ! is_file( $path ) ) { continue; }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_filesize, WordPress.PHP.NoSilencedErrors.Discouraged -- Read-only stat of a verified local uploads file; missing files are skipped.
                $size = @filesize( $path );
                if ( false !== $size ) { $bytes += $size; ++$measured; }
            }
        }
        $memory = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
        return [ 'total' => $total, 'images' => $images, 'formats' => $formats, 'free' => $free, 'bytes' => $bytes, 'measured' => $measured, 'checked' => $checked, 'memory' => ini_get( 'memory_limit' ), 'php' => PHP_VERSION, 'upload' => wp_max_upload_size(), 'gd' => extension_loaded( 'gd' ), 'imagick' => extension_loaded( 'imagick' ), 'webp' => wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ), 'avif' => wp_image_editor_supports( [ 'mime_type' => 'image/avif' ] ), 'woo' => class_exists( 'WooCommerce' ), 'recommended' => ( $total > 500 || ( $memory > 0 && $memory < 256 * MB_IN_BYTES ) ) ? '10' : '25' ];
    }

    private function radio( $name, $value, $selected, $title, $desc = '', $icon = '' ) {
        ?> <label class="eim-s-choice"><input type="radio" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" <?php checked( $value, $selected ); ?>><span class="eim-s-choice-body"><?php if ( $icon ) : ?><span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span><?php endif; ?><span><strong><?php echo esc_html( $title ); ?></strong><?php if ( $desc ) : ?><small><?php echo esc_html( $desc ); ?></small><?php endif; ?></span></span></label><?php
    }
    private function stat( $label, $value ) { ?><div class="eim-s-stat"><span><?php echo esc_html( $label ); ?></span><strong><?php echo esc_html( $value ); ?></strong></div><?php }
    private function btn( $value, $label, $class = '' ) { ?><button type="submit" form="eim-setup-form" name="eim_intent" value="<?php echo esc_attr( $value ); ?>" class="eim-s-btn <?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button><?php }

    public function render() {
        if ( ! eim_current_user_can_manage() ) { return; }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only documentation view.
        if ( isset( $_GET['eim_docs'] ) ) { $this->render_documentation(); return; }
        $s = $this->state(); $pro = eim_is_pro_active(); $step = max( 1, min( 5, (int) $s['step'] ) );
        if ( $pro && 4 === $step ) { $step = 5; $s['step'] = 5; $this->save( $s ); }
        $labels = [ 1 => __( 'Your goal', 'calliope-media-import-export' ), 2 => __( 'Site analysis', 'calliope-media-import-export' ), 3 => __( 'Your workflow', 'calliope-media-import-export' ), 4 => __( 'Discover Pro', 'calliope-media-import-export' ), 5 => __( 'Ready to go', 'calliope-media-import-export' ) ];
        if ( $pro ) { unset( $labels[4] ); }
        $hints = [ 1 => __( 'Choose what you want to do.', 'calliope-media-import-export' ), 2 => __( 'Check your library and server.', 'calliope-media-import-export' ), 3 => __( 'Prepare your first operation.', 'calliope-media-import-export' ), 4 => __( 'See what else is possible.', 'calliope-media-import-export' ), 5 => __( 'Open the right tool.', 'calliope-media-import-export' ) ];
        $ordinal = array_search( $step, array_keys( $labels ), true ) + 1;
        ?>
        <div class="wrap eim-s-wrap"><div class="eim-s-shell">
        <header class="eim-s-header"><div class="eim-s-brand"><img src="<?php echo esc_url( EIM_URL . 'assets/images/icon-256x256.png' ); ?>" alt="" width="48" height="48"><div><strong>Export/Import Media</strong><span><?php esc_html_e( 'Your WordPress media library, made easier.', 'calliope-media-import-export' ); ?></span></div></div><span class="eim-s-pill"><?php esc_html_e( 'Initial setup', 'calliope-media-import-export' ); ?></span></header>
        <div class="eim-s-layout"><aside class="eim-s-side"><p class="eim-s-kicker"><?php esc_html_e( 'GETTING STARTED', 'calliope-media-import-export' ); ?></p><ol class="eim-s-rail" aria-label="<?php esc_attr_e( 'Setup progress', 'calliope-media-import-export' ); ?>">
        <?php $i = 0; foreach ( $labels as $n => $label ) : ++$i; ?><li class="<?php echo esc_attr( $n === $step ? 'current' : ( $n < $step ? 'done' : '' ) ); ?>" <?php if ( $n === $step ) : ?>aria-current="step"<?php endif; ?>><span class="eim-s-num"><?php echo esc_html( $n < $step ? '✓' : $i ); ?></span><div><strong><?php echo esc_html( $label ); ?></strong><small><?php echo esc_html( $hints[ $n ] ); ?></small></div></li><?php endforeach; ?></ol>
        <div class="eim-s-side-note"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span><strong><?php esc_html_e( 'Need help?', 'calliope-media-import-export' ); ?></strong><p><a href="https://calliopewp.com/export-import-media/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Documentation', 'calliope-media-import-export' ); ?> ↗</a></p><p><a href="https://calliopewp.com/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit CalliopeWP', 'calliope-media-import-export' ); ?> ↗</a></p></div><span class="eim-s-credit">CALLIOPEWP · <?php echo esc_html( EIM_VERSION ); ?></span></aside>
        <main class="eim-s-main"><form id="eim-setup-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="eim_setup_step"><?php wp_nonce_field( 'eim_setup_step' ); ?>
        <div class="eim-s-kicker"><?php /* translators: 1: current step, 2: total steps. */ echo esc_html( sprintf( __( 'STEP %1$d OF %2$d', 'calliope-media-import-export' ), $ordinal, count( $labels ) ) ); ?> · <?php echo esc_html( $labels[ $step ] ); ?></div><div class="eim-s-track" role="progressbar" aria-label="<?php esc_attr_e( 'Setup progress', 'calliope-media-import-export' ); ?>" aria-valuenow="<?php echo esc_attr( $ordinal ); ?>" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( count( $labels ) ); ?>"><?php foreach ( $labels as $n => $label ) : ?><span class="<?php echo $n <= $step ? 'filled' : ''; ?>"></span><?php endforeach; ?></div>
        <?php if ( 1 === $step ) : ?>
        <h1><?php esc_html_e( 'Welcome! What would you like to do?', 'calliope-media-import-export' ); ?></h1><p class="eim-s-lead"><?php esc_html_e( 'Let us prepare the right workflow for your media library in just a few steps.', 'calliope-media-import-export' ); ?></p><div class="eim-s-choices">
        <?php $this->radio( 'eim_goal', 'export', $s['goal'], __( 'Export my media', 'calliope-media-import-export' ), __( 'Create a CSV with URLs, paths and metadata.', 'calliope-media-import-export' ), 'download' );
        $this->radio( 'eim_goal', 'import', $s['goal'], __( 'Import new media', 'calliope-media-import-export' ), __( 'Add files from a CSV or a list of direct URLs.', 'calliope-media-import-export' ), 'upload' );
        $this->radio( 'eim_goal', 'migrate', $s['goal'], __( 'Move to another WordPress site', 'calliope-media-import-export' ), __( 'Prepare a source export or a destination import.', 'calliope-media-import-export' ), 'randomize' );
        ?><button type="submit" name="eim_intent" value="documentation" class="eim-s-choice eim-s-doc-choice"><span class="eim-s-choice-body"><span class="dashicons dashicons-book-alt" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Documentation', 'calliope-media-import-export' ); ?></strong><small><?php esc_html_e( 'Open the user guide without continuing setup.', 'calliope-media-import-export' ); ?></small></span><span class="dashicons dashicons-arrow-right-alt2 eim-s-doc-arrow" aria-hidden="true"></span></span></button></div>
        <?php elseif ( 2 === $step ) : ?>
        <h1><?php esc_html_e( 'Let us check your media library.', 'calliope-media-import-export' ); ?></h1><p class="eim-s-lead"><?php esc_html_e( 'A quick, local check helps you understand your files and server limits before you start.', 'calliope-media-import-export' ); ?></p>
        <?php if ( empty( $s['scan'] ) ) : ?><div class="eim-s-callout"><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><div><strong><?php esc_html_e( 'Local, read-only analysis', 'calliope-media-import-export' ); ?></strong><p><?php esc_html_e( 'Count attachments, check image formats, sample local file sizes and inspect server limits. No full disk scan is performed.', 'calliope-media-import-export' ); ?></p><?php $this->btn( 'scan', __( 'Analyze my site', 'calliope-media-import-export' ), 'primary' ); ?></div></div><?php else : $a = $s['scan']; $complete = $a['measured'] === $a['total'] && $a['checked'] === $a['total']; ?>
        <div class="eim-s-stats"><?php $this->stat( __( 'Media attachments', 'calliope-media-import-export' ), number_format_i18n( $a['total'] ) ); $this->stat( __( 'Images', 'calliope-media-import-export' ), number_format_i18n( $a['images'] ) ); $this->stat( __( 'Measured attached files', 'calliope-media-import-export' ), $a['measured'] || $complete ? size_format( $a['bytes'], 1 ) : __( 'Unavailable', 'calliope-media-import-export' ) ); $this->stat( __( 'Free space on volume', 'calliope-media-import-export' ), false !== $a['free'] ? size_format( $a['free'], 1 ) : __( 'Unavailable', 'calliope-media-import-export' ) ); ?></div>
        <p class="eim-s-muted"><?php /* translators: 1: measured local files, 2: total attachments. */ echo esc_html( sprintf( __( 'Measured %1$s of %2$s attachments (up to 100 recent records). Thumbnails, unregistered files and remote storage are excluded. Volume free space is not your hosting account quota.', 'calliope-media-import-export' ), number_format_i18n( $a['measured'] ), number_format_i18n( $a['total'] ) ) ); ?></p>
        <?php if ( ! $complete && $a['measured'] > 0 ) : ?><div class="eim-s-note"><?php /* translators: %s: approximate storage size. */ echo esc_html( sprintf( __( 'Rough size estimate: %s if the measured sample is representative. Actual usage may be very different.', 'calliope-media-import-export' ), size_format( $a['bytes'] / $a['measured'] * $a['total'], 1 ) ) ); ?></div><?php endif; ?>
        <?php if ( $a['formats'] ) : ?><h2><?php esc_html_e( 'Detected file formats', 'calliope-media-import-export' ); ?></h2><div class="eim-s-formats"><?php foreach ( $a['formats'] as $mime => $count ) : ?><span><?php echo esc_html( ( EIM_Config::get_export_file_format_options()[ $mime ] ?? $mime ) ); ?> <strong><?php echo esc_html( number_format_i18n( $count ) ); ?></strong></span><?php endforeach; ?></div><?php endif; ?>
        <h2><?php esc_html_e( 'Server readiness', 'calliope-media-import-export' ); ?></h2><div class="eim-s-tech"><span>PHP <b><?php echo esc_html( $a['php'] ); ?></b></span><span><?php esc_html_e( 'PHP memory', 'calliope-media-import-export' ); ?> <b><?php echo esc_html( $a['memory'] ); ?></b></span><span><?php esc_html_e( 'Upload limit', 'calliope-media-import-export' ); ?> <b><?php echo esc_html( size_format( $a['upload'] ) ); ?></b></span><?php foreach ( [ 'GD' => 'gd', 'Imagick' => 'imagick', 'WebP' => 'webp', 'AVIF' => 'avif', 'WooCommerce' => 'woo' ] as $label => $k ) : ?><span><?php echo esc_html( $label ); ?> <b><?php echo $a[$k] ? esc_html__( 'Available', 'calliope-media-import-export' ) : esc_html__( 'Not detected', 'calliope-media-import-export' ); ?></b></span><?php endforeach; ?></div><?php if ( 0 === $a['total'] ) : ?><p class="eim-s-note"><?php esc_html_e( 'Your library is empty. Importing new media may be the best starting point.', 'calliope-media-import-export' ); ?></p><?php endif; ?><?php $this->stat( __( 'Rows per batch:', 'calliope-media-import-export' ), $a['recommended'] ); $this->btn( 'scan', __( 'Check again', 'calliope-media-import-export' ), 'secondary' ); endif; ?>
        <?php elseif ( 3 === $step ) : ?>
        <h1><?php esc_html_e( 'Prepare your first workflow.', 'calliope-media-import-export' ); ?></h1><p class="eim-s-lead"><?php if ( 'migrate' === $s['goal'] ) { esc_html_e( 'Choose whether this is the source or destination site.', 'calliope-media-import-export' ); } elseif ( 'export' === $s['goal'] ) { esc_html_e( 'Choose your filters now. You can download your CSV at the end or open the main tool to continue.', 'calliope-media-import-export' ); } elseif ( 'import' === $s['goal'] ) { esc_html_e( 'Choose how you will provide your media. Preview the selection before importing.', 'calliope-media-import-export' ); } ?></p>
        <?php if ( 'migrate' === $s['goal'] ) : ?><h2><?php esc_html_e( 'Which site is this?', 'calliope-media-import-export' ); ?></h2><div class="eim-s-choices"><?php $this->radio( 'eim_route', 'export', $s['route'], __( 'Source site — export CSV', 'calliope-media-import-export' ) ); $this->radio( 'eim_route', 'import', $s['route'], __( 'Destination site — import CSV', 'calliope-media-import-export' ) ); ?></div><p class="eim-s-note"><?php esc_html_e( 'A CSV contains media data, not the files themselves. Keep source URLs reachable or copy the files to the destination uploads folder first.', 'calliope-media-import-export' ); ?></p><?php endif; ?>
        <?php if ( in_array( $s['goal'], [ 'export', 'migrate' ], true ) ) : ?>
            <div data-eim-route-panel="export"><h2><?php esc_html_e( 'Export scope', 'calliope-media-import-export' ); ?></h2>
            <label class="eim-s-select" for="eim_media"><?php esc_html_e( 'Media Type:', 'calliope-media-import-export' ); ?> <select id="eim_media" name="eim_media"><?php foreach ( EIM_Config::get_export_media_type_options() as $value => $label ) : ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $s['media'] ); ?>><?php echo esc_html( is_array( $label ) ? ( $label['label'] ?? $value ) : $label ); ?></option><?php endforeach; ?></select></label>
            <?php self::render_format_choices( $s['formats'], $s['media'] ); ?>
            <div class="eim-s-export-extra"><label><strong><?php esc_html_e( 'Date Range (Optional):', 'calliope-media-import-export' ); ?></strong><span><input type="date" aria-label="<?php esc_attr_e( 'Start date', 'calliope-media-import-export' ); ?>" name="eim_start_date" value="<?php echo esc_attr( $s['start_date'] ); ?>"> <?php esc_html_e( 'to', 'calliope-media-import-export' ); ?> <input type="date" aria-label="<?php esc_attr_e( 'End date', 'calliope-media-import-export' ); ?>" name="eim_end_date" value="<?php echo esc_attr( $s['end_date'] ); ?>"></span></label><label for="eim_attachment_filter"><strong><?php esc_html_e( 'Filter by Attachment:', 'calliope-media-import-export' ); ?></strong><select id="eim_attachment_filter" name="eim_attachment_filter"><?php foreach ( EIM_Config::get_export_attachment_filter_options() as $value => $label ) : if ( is_array( $label ) ) { if ( ! empty( $label['requires_class'] ) && ! class_exists( $label['requires_class'] ) ) { continue; } $label = $label['label']; } ?><option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $s['attachment'] ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?></select></label></div>
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice.
            if ( isset( $_GET['eim_setup_dates'] ) ) : ?><p class="eim-s-note" role="alert"><?php esc_html_e( 'The end date must be on or after the start date.', 'calliope-media-import-export' ); ?></p><?php endif; ?>
            <p class="eim-s-muted"><?php esc_html_e( 'The standard CSV includes URLs, relative paths, titles, alt text, captions and descriptions.', 'calliope-media-import-export' ); ?></p>
        </div><?php endif; ?>
        <?php if ( in_array( $s['goal'], [ 'import', 'migrate' ], true ) ) : ?><div data-eim-route-panel="import"><h2><?php esc_html_e( 'Import source', 'calliope-media-import-export' ); ?></h2><div class="eim-s-choices"><?php $this->radio( 'eim_source', 'remote', $s['source'], __( 'Upload a CSV with remote URLs', 'calliope-media-import-export' ), __( 'Download files listed in your CSV from another website.', 'calliope-media-import-export' ) ); $this->radio( 'eim_source', 'direct', $s['source'], __( 'Paste direct media URLs', 'calliope-media-import-export' ), __( 'Enter one direct file URL per line. No CSV needed.', 'calliope-media-import-export' ) ); $this->radio( 'eim_source', 'local', $s['source'], __( 'Upload a CSV for local files', 'calliope-media-import-export' ), __( 'Files already exist in this site’s uploads folder.', 'calliope-media-import-export' ) ); ?></div><label class="eim-s-select"><?php esc_html_e( 'Rows per batch:', 'calliope-media-import-export' ); ?> <select name="eim_batch"><?php foreach ( [ '10', '25', '50' ] as $batch ) : ?><option value="<?php echo esc_attr( $batch ); ?>" <?php selected( $batch, $s['batch'] ); ?>><?php echo esc_html( $batch ); ?></option><?php endforeach; ?></select></label><p class="eim-s-muted"><?php esc_html_e( 'Start with small batches on shared hosting. Review the preview before importing and keep the browser tab open in Free.', 'calliope-media-import-export' ); ?></p></div><?php endif; ?>
        <?php elseif ( 4 === $step ) : $this->offer( $s['goal'] ); else : ?>
        <div class="eim-s-finish <?php echo 'import' === $s['route'] ? 'eim-s-import-finish' : ''; ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><h1><?php echo 'import' === $s['route'] ? ( 'direct' === $s['source'] ? esc_html__( 'Import from direct URLs', 'calliope-media-import-export' ) : esc_html__( 'Import your CSV', 'calliope-media-import-export' ) ) : esc_html__( 'You are ready to go!', 'calliope-media-import-export' ); ?></h1><p class="eim-s-lead"><?php esc_html_e( 'Your workflow is prepared. Nothing has been imported or changed yet.', 'calliope-media-import-export' ); ?></p>
        <?php if ( 'export' === $s['route'] ) : ?>
            <div class="eim-s-export-summary"><strong><?php esc_html_e( 'Your export selection', 'calliope-media-import-export' ); ?></strong><p><?php $formats = EIM_Config::get_export_file_format_options(); $media_types = EIM_Config::get_export_media_type_options(); echo esc_html( $s['formats'] ? implode( ', ', array_map( static function( $mime ) use ( $formats ) { return $formats[ $mime ] ?? $mime; }, $s['formats'] ) ) : ( $media_types[ $s['media'] ] ?? $s['media'] ) ); ?></p><?php if ( $s['start_date'] || $s['end_date'] ) : ?><p><?php echo esc_html( $s['start_date'] . ' – ' . $s['end_date'] ); ?></p><?php endif; ?><?php if ( 'all' !== $s['attachment'] ) : $attachment_options = EIM_Config::get_export_attachment_filter_options(); $label = $attachment_options[ $s['attachment'] ] ?? $s['attachment']; ?><p><?php echo esc_html( is_array( $label ) ? $label['label'] : $label ); ?></p><?php endif; ?><p><?php esc_html_e( 'Download your filtered CSV and import it on the destination WordPress site. The CSV contains media URLs and metadata, not the binary files.', 'calliope-media-import-export' ); ?></p></div>
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only notice.
            if ( isset( $_GET['eim_setup_empty'] ) ) : ?><p class="eim-s-note" role="alert"><?php esc_html_e( 'No media match these filters. Go back to change your selection.', 'calliope-media-import-export' ); ?></p><?php endif; ?>
            <?php $this->btn( 'download', __( 'Download CSV', 'calliope-media-import-export' ), 'primary eim-s-download' ); ?>
        <?php elseif ( 'import' === $s['route'] ) : ?><div class="eim-s-note"><?php echo 'direct' === $s['source'] ? esc_html__( 'Paste direct media URLs below and review the preview before importing.', 'calliope-media-import-export' ) : esc_html__( 'Upload your CSV below, review its preview, then start importing when you are ready.', 'calliope-media-import-export' ); ?></div><?php endif; ?></div>
        <?php endif; ?>
        </form>

        <?php if ( 5 === $step && 'import' === $s['route'] ) : $admin = eim_get_service( 'admin' ); if ( $admin instanceof EIM_Admin ) { $admin->render_setup_import( $s ); } endif; ?>

        <footer class="eim-s-actions"><div><?php if ( $step > 1 ) { $this->btn( 'back', __( 'Back', 'calliope-media-import-export' ), 'secondary' ); } if ( $step < 5 ) { $this->btn( 'skip', __( 'Skip setup', 'calliope-media-import-export' ), 'quiet' ); } ?></div><div><?php if ( 5 === $step ) { $this->btn( 'restart', __( 'Start again', 'calliope-media-import-export' ), 'secondary' ); $this->btn( 'finish', __( 'Open my workspace', 'calliope-media-import-export' ), 'secondary' ); } else { $this->btn( 'next', 4 === $step ? __( 'Continue with Free', 'calliope-media-import-export' ) : __( 'Continue', 'calliope-media-import-export' ), 'primary' ); } ?></div></footer>
        </main></div></div></div>
        <?php
    }
    private function render_documentation() {
        ?>
        <div class="wrap eim-s-wrap"><div class="eim-s-shell eim-doc-shell">
            <header class="eim-s-header"><div class="eim-s-brand"><img src="<?php echo esc_url( EIM_URL . 'assets/images/icon-256x256.png' ); ?>" alt="" width="48" height="48"><div><strong>Export/Import Media</strong><span>CALLIOPEWP · <?php echo esc_html( EIM_VERSION ); ?></span></div></div></header>
            <div class="eim-doc-hero"><p class="eim-doc-kicker"><?php esc_html_e( 'Documentation', 'calliope-media-import-export' ); ?></p><h1><?php esc_html_e( 'Your guide to the media library', 'calliope-media-import-export' ); ?></h1><p><?php esc_html_e( 'Learn how to export, import and move media between WordPress sites, with practical examples and answers to common problems.', 'calliope-media-import-export' ); ?></p></div>
            <div class="eim-doc-layout"><nav class="eim-doc-nav" aria-labelledby="eim-doc-nav-title"><h2 id="eim-doc-nav-title"><?php esc_html_e( 'On this page', 'calliope-media-import-export' ); ?></h2><ol><li><a href="#eim-doc-start"><?php esc_html_e( 'Before you start', 'calliope-media-import-export' ); ?></a></li><li><a href="#eim-doc-export"><?php esc_html_e( 'Export my media', 'calliope-media-import-export' ); ?></a></li><li><a href="#eim-doc-import"><?php esc_html_e( 'Choose the right import method', 'calliope-media-import-export' ); ?></a></li><li><a href="#eim-doc-csv"><?php esc_html_e( 'Prepare and map your CSV', 'calliope-media-import-export' ); ?></a></li><li><a href="#eim-doc-safe"><?php esc_html_e( 'Import safely', 'calliope-media-import-export' ); ?></a></li><li><a href="#eim-doc-migrate"><?php esc_html_e( 'Move to another WordPress site', 'calliope-media-import-export' ); ?></a></li><li><a href="#eim-doc-faq"><?php esc_html_e( 'Troubleshooting', 'calliope-media-import-export' ); ?></a></li></ol></nav>
            <main class="eim-doc-content">
                <section id="eim-doc-start" aria-labelledby="eim-doc-start-title"><h2 id="eim-doc-start-title"><span class="eim-doc-number">01</span><?php esc_html_e( 'Before you start', 'calliope-media-import-export' ); ?></h2><p><?php esc_html_e( 'A CSV is a spreadsheet of media records, not a ZIP backup. It contains addresses and metadata. Remote import downloads the actual files; local import registers files already present in uploads.', 'calliope-media-import-export' ); ?></p><div class="eim-doc-note"><span class="dashicons dashicons-shield" aria-hidden="true"></span><p><?php esc_html_e( 'Make a backup before a large import. Check that the destination has enough storage and that you have permission to use the source files.', 'calliope-media-import-export' ); ?></p></div></section>

                <section id="eim-doc-export" aria-labelledby="eim-doc-export-title"><h2 id="eim-doc-export-title"><span class="eim-doc-number">02</span><?php esc_html_e( 'Export my media', 'calliope-media-import-export' ); ?></h2><ol class="eim-doc-steps"><li><?php esc_html_e( 'Open Export/Import Media and choose the export section. Select the media category and, where available, the formats detected in your library. Leave the format selection empty to include the entire selected category.', 'calliope-media-import-export' ); ?></li><li><?php esc_html_e( 'Optionally narrow the results by upload date or attachment context. Product attachment filters are available when WooCommerce is active. Download the CSV and keep it for the destination site or your own audit.', 'calliope-media-import-export' ); ?></li></ol><div class="eim-doc-example"><p><?php esc_html_e( 'Example: choose Images, select PNG and WebP if present, and download only those records. The CSV does not contain the image binaries.', 'calliope-media-import-export' ); ?></p></div></section>

                <section id="eim-doc-import" aria-labelledby="eim-doc-import-title"><h2 id="eim-doc-import-title"><span class="eim-doc-number">03</span><?php esc_html_e( 'Choose the right import method', 'calliope-media-import-export' ); ?></h2><article class="eim-doc-method"><h3><span class="dashicons dashicons-media-spreadsheet" aria-hidden="true"></span><?php esc_html_e( 'Upload a CSV with remote URLs', 'calliope-media-import-export' ); ?></h3><p><?php esc_html_e( 'For a CSV exported from another website, choose remote CSV import. Upload the file, map its URL column to Absolute URL and review the preview before starting. The source files must be accessible from the destination server.', 'calliope-media-import-export' ); ?></p></article><article class="eim-doc-method"><h3><span class="dashicons dashicons-admin-links" aria-hidden="true"></span><?php esc_html_e( 'Paste direct media URLs', 'calliope-media-import-export' ); ?></h3><p><?php esc_html_e( 'For a list of file addresses without a spreadsheet, select direct URLs and paste one HTTP or HTTPS file address per line (up to 500). Validate the list and review the generated preview. Use file URLs, not gallery pages.', 'calliope-media-import-export' ); ?></p><pre><code>https://example.com/photo.png
https://example.com/catalog.pdf</code></pre></article><article class="eim-doc-method"><h3><span class="dashicons dashicons-portfolio" aria-hidden="true"></span><?php esc_html_e( 'Upload a CSV for local files', 'calliope-media-import-export' ); ?></h3><p><?php esc_html_e( 'For files already copied to the destination uploads directory, enable Local Import Mode and map Relative Path. For example, a path of /2026/12/photo.png refers to that file inside uploads. No remote download is attempted.', 'calliope-media-import-export' ); ?></p></article></section>

                <section id="eim-doc-csv" aria-labelledby="eim-doc-csv-title"><h2 id="eim-doc-csv-title"><span class="eim-doc-number">04</span><?php esc_html_e( 'Prepare and map your CSV', 'calliope-media-import-export' ); ?></h2><p><?php esc_html_e( 'Keep the header row. Map unfamiliar column names to the corresponding fields in the preview. The following are examples; not every optional field is required.', 'calliope-media-import-export' ); ?></p><div class="eim-doc-table-wrap" tabindex="0"><table class="eim-doc-table"><thead><tr><th scope="col"><?php esc_html_e( 'CSV column', 'calliope-media-import-export' ); ?></th><th scope="col"><?php esc_html_e( 'Example value', 'calliope-media-import-export' ); ?></th><th scope="col"><?php esc_html_e( 'Purpose', 'calliope-media-import-export' ); ?></th></tr></thead><tbody><tr><th scope="row"><code>Absolute URL</code></th><td><code>https://example.com/photo.png</code></td><td><?php esc_html_e( 'Source file address for remote import.', 'calliope-media-import-export' ); ?></td></tr><tr><th scope="row"><code>Relative Path</code></th><td><code>/2026/12/photo.png</code></td><td><?php esc_html_e( 'Path within uploads for local import or folder preservation.', 'calliope-media-import-export' ); ?></td></tr><tr><th scope="row"><code>Title / Alt Text</code></th><td><code>Mountain landscape</code></td><td><?php esc_html_e( 'Attachment title and descriptive alternative text.', 'calliope-media-import-export' ); ?></td></tr><tr><th scope="row"><code>Caption / Description</code></th><td><code>Summer collection</code></td><td><?php esc_html_e( 'Optional caption and longer description.', 'calliope-media-import-export' ); ?></td></tr></tbody></table></div><pre><code>Absolute URL,Title,Alt Text
https://example.com/photo.png,Landscape,Mountain landscape</code></pre><p><a class="eim-doc-download" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=eim_download_sample_csv' ), 'eim_download_sample_csv' ) ); ?>"><span class="dashicons dashicons-download" aria-hidden="true"></span> <?php esc_html_e( 'Download sample CSV', 'calliope-media-import-export' ); ?></a></p></section>

                <section id="eim-doc-safe" aria-labelledby="eim-doc-safe-title"><h2 id="eim-doc-safe-title"><span class="eim-doc-number">05</span><?php esc_html_e( 'Import safely', 'calliope-media-import-export' ); ?></h2><ol class="eim-doc-steps"><li><?php esc_html_e( 'Review the preview and sample-based checks. Choose a small batch (10 rows is a conservative starting point on shared hosting). Start the import and keep the browser tab open in Free until processing finishes.', 'calliope-media-import-export' ); ?></li><li><?php esc_html_e( 'Keep folder paths if needed, skip thumbnail generation only if you plan to regenerate thumbnails later, and leave SVG import disabled unless you need it. Enabled SVGs must pass sanitization.', 'calliope-media-import-export' ); ?></li><li><?php esc_html_e( 'Check imported, skipped and failed rows in the final summary and download the import log. Free skips detected duplicates; it does not update existing attachments or provide rollback.', 'calliope-media-import-export' ); ?></li></ol></section>

                <section id="eim-doc-migrate" aria-labelledby="eim-doc-migrate-title"><h2 id="eim-doc-migrate-title"><span class="eim-doc-number">06</span><?php esc_html_e( 'Move to another WordPress site', 'calliope-media-import-export' ); ?></h2><div class="eim-doc-flow"><span>WordPress A<br><strong>CSV</strong></span><span aria-hidden="true">→</span><span>WordPress B<br><strong><?php esc_html_e( 'Import new media', 'calliope-media-import-export' ); ?></strong></span></div><p><?php esc_html_e( 'On the source site, export the media you need. On the destination, install the plugin and import that CSV in remote mode while the source URLs remain reachable, or copy the files first and use local mode.', 'calliope-media-import-export' ); ?></p><div class="eim-doc-note"><p><?php esc_html_e( 'Verify the new attachments and metadata before taking the old site offline. Media import is not a full website migration: it does not migrate posts, recreate galleries or assign imported images to WooCommerce products.', 'calliope-media-import-export' ); ?></p></div></section>

                <section id="eim-doc-faq" aria-labelledby="eim-doc-faq-title"><h2 id="eim-doc-faq-title"><span class="eim-doc-number">07</span><?php esc_html_e( 'Troubleshooting', 'calliope-media-import-export' ); ?></h2><details><summary><?php esc_html_e( 'No files in the export?', 'calliope-media-import-export' ); ?></summary><p><?php esc_html_e( 'Check the selected category, formats, dates and attachment context. Try removing filters to confirm that the library contains matching records.', 'calliope-media-import-export' ); ?></p></details><details><summary><?php esc_html_e( 'Remote files fail to download?', 'calliope-media-import-export' ); ?></summary><p><?php esc_html_e( 'Verify the direct URL, access permissions and source availability. Check the import log for HTTP errors, unsupported file types or server limits. Do not bypass access restrictions.', 'calliope-media-import-export' ); ?></p></details><details><summary><?php esc_html_e( 'Import stops or runs slowly?', 'calliope-media-import-export' ); ?></summary><p><?php esc_html_e( 'Reduce the batch size, check storage and PHP limits, and inspect the log before retrying. Confirm the imported attachments before restarting a large job.', 'calliope-media-import-export' ); ?></p></details><details><summary><?php esc_html_e( 'Why were rows skipped?', 'calliope-media-import-export' ); ?></summary><p><?php esc_html_e( 'Free skips detected matches to prevent duplicates. Review the summary and log to distinguish skipped duplicates from errors. Updating existing records is a Pro workflow.', 'calliope-media-import-export' ); ?></p></details></section>

                <footer class="eim-doc-footer"><a class="eim-s-btn primary" href="<?php echo esc_url( self::url() ); ?>"><span aria-hidden="true">←</span> <?php esc_html_e( 'Back to setup wizard', 'calliope-media-import-export' ); ?></a></footer>
            </main></div>
        </div></div>
        <?php
    }
    public static function render_format_choices( $selected = [], $media = 'all' ) {
        $options = EIM_Config::get_export_file_format_options();
        $counts = EIM_Config::detected_format_counts();
        ?>
        <input type="hidden" name="eim_dynamic_formats" value="1">
        <fieldset class="eim-format-filter"><legend><?php esc_html_e( 'Specific file formats (optional)', 'calliope-media-import-export' ); ?></legend>
            <p><?php esc_html_e( 'Only formats found in your library are listed. Leave all unchecked to export every format in the selected media type.', 'calliope-media-import-export' ); ?></p>
            <div class="eim-format-grid"><?php foreach ( $counts as $mime => $count ) : $category = EIM_Config::format_category( $mime ); ?>
                <label data-eim-format-category="<?php echo esc_attr( $category ); ?>"><input type="checkbox" name="eim_file_formats[]" value="<?php echo esc_attr( $mime ); ?>" <?php checked( in_array( $mime, (array) $selected, true ) && ( 'all' === $media || $category === $media ) ); ?>> <span><?php echo esc_html( $options[ $mime ] ?? $mime ); ?> <small class="eim-format-count"><?php echo esc_html( number_format_i18n( $count ) ); ?></small></span></label><?php endforeach; ?></div>
            <p class="eim-format-empty" role="status" <?php if ( $counts ) { echo 'hidden'; } ?>><?php esc_html_e( 'No files of this media type were found in your library.', 'calliope-media-import-export' ); ?></p>
        </fieldset><?php
    }
    private function offer( $goal ) {
        $message = 'migrate' === $goal ? __( 'Move larger libraries with background jobs and restore points.', 'calliope-media-import-export' ) : ( 'export' === $goal ? __( 'Turn your CSV into a powerful way to update existing media and SEO metadata.', 'calliope-media-import-export' ) : __( 'Handle larger media jobs with more control and fewer repetitive steps.', 'calliope-media-import-export' ) );
        ?><div class="eim-s-pro-hero"><span class="eim-s-pro-tag">EXPORT/IMPORT MEDIA PRO</span><h1><?php esc_html_e( 'Make every media task easier with Pro.', 'calliope-media-import-export' ); ?></h1><p><?php echo esc_html( $message ); ?></p><p class="eim-s-pro-from"><?php esc_html_e( 'Get all Pro tools from US$19', 'calliope-media-import-export' ); ?></p></div>
        <h2 class="eim-s-compare-title"><?php esc_html_e( 'See what you can do with Free and Pro', 'calliope-media-import-export' ); ?></h2>
        <div class="eim-s-compare-wrap"><table class="eim-s-compare"><thead><tr><th scope="col"><?php esc_html_e( 'What you can do', 'calliope-media-import-export' ); ?></th><th scope="col"><?php esc_html_e( 'Free', 'calliope-media-import-export' ); ?></th><th scope="col">Pro</th></tr></thead><tbody>
        <?php $rows = [
            [ __( 'Export CSV and import new media', 'calliope-media-import-export' ), true ],
            [ __( 'Preview CSV, map columns and skip duplicates', 'calliope-media-import-export' ), true ],
            [ __( 'Update alt text, titles and descriptions on existing media', 'calliope-media-import-export' ), false ],
            [ __( 'Replace files while keeping attachment IDs', 'calliope-media-import-export' ), false ],
            [ __( 'Restore points and rollback for supported operations', 'calliope-media-import-export' ), false ],
            [ __( 'Background processing for larger jobs', 'calliope-media-import-export' ), false ],
            [ __( 'WebP and AVIF conversion where supported', 'calliope-media-import-export' ), false ],
            [ __( 'Saved workflows, remote CSV sources and history', 'calliope-media-import-export' ), false ],
            [ __( 'Optional scheduled automations', 'calliope-media-import-export' ), false ],
        ]; foreach ( $rows as $row ) : ?><tr><th scope="row"><?php echo esc_html( $row[0] ); ?></th><td><?php if ( $row[1] ) : ?><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Included', 'calliope-media-import-export' ); ?></span><?php else : ?><span aria-hidden="true">—</span><span class="screen-reader-text"><?php esc_html_e( 'Not included', 'calliope-media-import-export' ); ?></span><?php endif; ?></td><td><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><span class="screen-reader-text"><?php esc_html_e( 'Included', 'calliope-media-import-export' ); ?></span></td></tr><?php endforeach; ?>
        </tbody></table></div><div class="eim-s-value"><strong><?php esc_html_e( 'One upgrade, many hours saved.', 'calliope-media-import-export' ); ?></strong><p><?php esc_html_e( 'Edit existing media in bulk instead of opening files one by one. Replace images without losing their attachment IDs, and use supported restore points before risky changes.', 'calliope-media-import-export' ); ?></p></div><div class="eim-s-plans"><div class="eim-s-plan featured"><span class="eim-s-kicker">PERSONAL PRO</span><strong class="eim-s-price">US$19</strong><p><?php esc_html_e( 'One WordPress site', 'calliope-media-import-export' ); ?></p><a class="eim-s-btn primary" href="<?php echo esc_url( add_query_arg( [ 'add-to-cart' => 310, 'quantity' => 1, 'utm_source' => 'wordpress_plugin', 'utm_medium' => 'referral', 'utm_campaign' => 'eim_free_to_pro', 'utm_content' => 'setup_personal' ], 'https://calliopewp.com/checkout/' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get Personal Pro', 'calliope-media-import-export' ); ?></a></div><div class="eim-s-plan"><span class="eim-s-kicker">AGENCY PRO</span><strong class="eim-s-price">US$49</strong><p><?php esc_html_e( 'Unlimited WordPress sites', 'calliope-media-import-export' ); ?> · <?php esc_html_e( 'Priority email support', 'calliope-media-import-export' ); ?></p><a class="eim-s-btn secondary" href="<?php echo esc_url( add_query_arg( [ 'add-to-cart' => 395, 'quantity' => 1, 'utm_source' => 'wordpress_plugin', 'utm_medium' => 'referral', 'utm_campaign' => 'eim_free_to_pro', 'utm_content' => 'setup_agency' ], 'https://calliopewp.com/checkout/' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get Agency Pro', 'calliope-media-import-export' ); ?></a></div></div><p class="eim-s-muted"><?php esc_html_e( '365 days of updates and support. Manual renewal only. No recurring charges. 7-day money-back guarantee.', 'calliope-media-import-export' ); ?></p><a href="https://calliopewp.com/export-import-media/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Compare Free and Pro', 'calliope-media-import-export' ); ?></a><p class="eim-s-muted"><?php esc_html_e( 'Free remains fully available for CSV exports and new media imports. Upgrading is optional.', 'calliope-media-import-export' ); ?></p><?php
    }
}
