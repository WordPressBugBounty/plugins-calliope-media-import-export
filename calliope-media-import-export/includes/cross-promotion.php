<?php
if ( ! defined( 'ABSPATH' ) ) exit;
// Local-only contextual links. No tracking or remote assets in the Free plugin.
function eim_cross_installed() {
    if ( ! function_exists( 'get_plugins' ) ) require_once ABSPATH . 'wp-admin/includes/plugin.php';
    foreach ( get_plugins() as $file => $plugin ) {
        if ( in_array( strtolower( (string) ( $plugin['TextDomain'] ?? '' ) ), array('seo-magico', 'seo-magico-pro-addon'), true ) ) return true;
        if ( in_array( strtolower( basename( $file ) ), array('seo-magico.php', 'seo-magico-pro-addon.php'), true ) ) return true;
    }
    return false;
}
function eim_cross_copy() {
    static $copy = null;
    if ( null === $copy ) $copy = json_decode( file_get_contents( __DIR__ . '/cross-copy.json' ), true );
    $locale = strtolower( str_replace( '-', '_', determine_locale() ) );
    $lang = explode( '_', $locale )[0];
    return $copy[ $lang ] ?? $copy['en'];
}
function eim_cross_link( $url = '' ) {
    if ( eim_cross_installed() ) return;
    $text = eim_cross_copy();
    echo '<a href="' . esc_url( $url ?: 'https://seomagic.click/' ) . '">' . esc_html( $text[2] ) . '</a>';
}
function eim_cross_card( $hidden = false ) {
    if ( eim_cross_installed() ) return;
    $text = eim_cross_copy();
    $image = dirname( __DIR__ ) . '/assets/images/related-preview.webp';
    $image_url = plugins_url( 'assets/images/related-preview.webp', dirname( __DIR__ ) . '/export-import-media.php' );
    echo '<aside class="eim-cross-card" ' . ( $hidden ? 'hidden' : '' ) . ' style="margin:16px 0;padding:14px;border:1px solid #c3c4c7;border-radius:6px;background:#fff;color:#1d2327;max-width:720px;display:' . ( $hidden ? 'none' : 'flex' ) . ';gap:16px;align-items:center">';
    if ( is_readable( $image ) ) echo '<img alt="" width="140" height="84" style="object-fit:cover;max-width:28%;height:auto;border:1px solid #dcdcde" src="' . esc_url( $image_url ) . '">';
    echo '<div><strong>' . esc_html( $text[0] ) . '</strong><p style="margin:5px 0">' . esc_html( $text[1] ) . '</p>';
    eim_cross_link();
    echo '</div></aside>';
}
