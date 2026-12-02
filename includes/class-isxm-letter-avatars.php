<?php
/**
 * Copyright (C) 2026 InsightX. GPLv3 or later. Original work by InsightX.
 *
 * ISXM_Letter_Avatars — Every avatar becomes a coloured circle with the
 * person's initials (two letters). Nothing is stored, Gravatar is never
 * asked, and get_avatar() costs no request at all: the circle is an <img>
 * with the SVG inline as a data: URI (pre_get_avatar), cached along with
 * the page. Pair with turning off
 * avatar storage in the social-login plugin. Stored profile pictures are
 * left untouched and come back if this is turned off.
 *
 * Callers that need an image URL (get_avatar_url(), REST API) get
 * /?isxs_avatar=<letters>&h=<hue>, a small SVG this site draws on the fly.
 * A real http(s) URL rather than a data: URI on purpose — esc_url() drops
 * the data: scheme and left a broken image in 0.2.37. Until 1.1.3 every
 * avatar went through that URL, so each one booted WordPress again.
 *
 * @since 0.2.37
 */
if ( ! defined( 'ABSPATH' ) ) exit;

class ISXM_Letter_Avatars {

    /** Query var of the SVG endpoint. */
    const QUERY_VAR = 'isxs_avatar';

    public function __construct() {
        // Last word on the URL: runs after social-login / avatar plugins
        // that set their own (stored) picture in pre_get_avatar_data.
        add_filter( 'get_avatar_data', [ $this, 'filter_avatar_data' ], PHP_INT_MAX, 2 );
        // get_avatar() — comments, reviews, the admin bar — gets the circle as
        // plain HTML: no image file, no request, nothing stored, cached with
        // the page itself. The URL above stays for callers that need one
        // (get_avatar_url(), the REST API, some themes).
        add_filter( 'pre_get_avatar', [ $this, 'filter_pre_get_avatar' ], PHP_INT_MAX, 3 );
        // Served whether or not the toggle is on, so a URL already sitting
        // in a page cache keeps rendering after it is switched off.
        if ( self::is_image_request( $_GET, is_admin() ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- public, read-only image
            add_action( 'init', [ __CLASS__, 'serve' ], 0 );
        }
    }

    /**
     * @param array $args        get_avatar_data() arguments (size, url, …).
     * @param mixed $id_or_email User ID, WP_User, WP_Post, WP_Comment or email.
     * @return array
     */
    public function filter_avatar_data( $args, $id_or_email ) {
        if ( ! ISXM_Settings::get( 'letter_avatars' ) ) {
            return $args;
        }
        list( $name, $seed ) = self::identify( $id_or_email );
        $args['url']          = self::url( self::initials( $name ), self::hue( $seed ) );
        $args['found_avatar'] = true;
        return $args;
    }

    /**
     * Filter: pre_get_avatar. The whole avatar as an inline circle.
     *
     * @param string|null $avatar      HTML from an earlier filter, or null.
     * @param mixed       $id_or_email See filter_avatar_data().
     * @param array       $args        get_avatar() arguments, defaults merged.
     * @return string|null|false
     */
    public function filter_pre_get_avatar( $avatar, $id_or_email, $args ) {
        if ( ! ISXM_Settings::get( 'letter_avatars' ) ) {
            return $avatar;
        }
        // Same switch core honours right after this filter.
        if ( empty( $args['force_display'] ) && ! get_option( 'show_avatars' ) ) {
            return false;
        }
        list( $name, $seed ) = self::identify( $id_or_email );
        return self::html( self::initials( $name ), self::hue( $seed ), is_array( $args ) ? $args : [], (string) ( $args['alt'] ?? '' ) !== '' ? (string) $args['alt'] : $name );
    }

    /**
     * The circle as a real <img>, the way core prints avatars, with the SVG
     * embedded as a data: URI — no file, no request, nothing stored. It has
     * to stay an <img>: themes size avatars with CSS like
     * `.header img.avatar { width: 24px }`, and 1.1.3's <span> ignored that
     * and showed a 96px circle in the header. Built here rather than via
     * get_avatar_data(), because core runs that URL through esc_url(), which
     * drops data: URIs.
     *
     * @param string $initials Up to two letters (already cleaned).
     * @param int    $hue      0–359.
     * @param array  $args     size / width / height / class / extra_attr / loading.
     * @param string $label    Alt text.
     * @return string
     */
    public static function html( $initials, $hue, array $args, $label ) {
        $w = max( 1, (int) ( $args['width'] ?? $args['size'] ?? 96 ) );
        $h = max( 1, (int) ( $args['height'] ?? $args['size'] ?? 96 ) );
        $class = [ 'avatar', 'avatar-' . (int) ( $args['size'] ?? $w ), 'photo', 'isxs-letter-avatar' ];
        if ( ! empty( $args['class'] ) ) {
            $class = array_merge( $class, (array) $args['class'] );
        }
        $src = 'data:image/svg+xml;base64,' . base64_encode( self::svg( $initials, $hue ) );
        $extra = isset( $args['extra_attr'] ) ? (string) $args['extra_attr'] : '';
        // As core: honour the lazy-load hint unless extra_attr already set one.
        if ( in_array( $args['loading'] ?? null, [ 'lazy', 'eager' ], true ) && ! preg_match( '/\bloading\s*=/', $extra ) ) {
            $extra .= ' loading="' . $args['loading'] . '"';
        }
        return sprintf(
            '<img alt="%s" src="%s" class="%s" height="%d" width="%d" decoding="async" %s/>',
            esc_attr( $label ),
            $src, // base64 alphabet only — nothing to escape
            esc_attr( implode( ' ', array_map( 'sanitize_html_class', $class ) ) ),
            $h,
            $w,
            // Core's own escape hatch for extra attributes, passed through as core does.
            $extra !== '' ? trim( $extra ) . ' ' : ''
        );
    }

    /**
     * Whether this request asks for an avatar image. Front end only, and
     * the colour must be present: the Media Library's own filter submits
     * an (empty) isxs_avatar too, and 0.2.38 answered that admin page with
     * a "?" circle instead of the list.
     */
    public static function is_image_request( array $query, $admin ) {
        return ! $admin && isset( $query[ self::QUERY_VAR ], $query['h'] ) && $query[ self::QUERY_VAR ] !== '';
    }

    /**
     * The avatar URL: only the letter and a colour, no email or user id.
     */
    public static function url( $initial, $hue ) {
        return home_url( '/' ) . '?' . self::QUERY_VAR . '=' . rawurlencode( $initial ) . '&h=' . (int) $hue;
    }

    /** Same person, same colour. */
    public static function hue( $seed ) {
        return abs( crc32( (string) $seed ) ) % 360;
    }

    /**
     * Endpoint: send the SVG for ?isxs_avatar=<letter>&h=<hue> and stop.
     */
    public static function serve() {
        // phpcs:disable WordPress.Security.NonceVerification -- public, read-only image
        $initial = self::clean_initial( isset( $_GET[ self::QUERY_VAR ] ) ? wp_unslash( (string) $_GET[ self::QUERY_VAR ] ) : '' );
        $hue     = self::clean_hue( isset( $_GET['h'] ) ? wp_unslash( (string) $_GET['h'] ) : '' );
        // phpcs:enable
        if ( ! headers_sent() ) {
            header( 'Content-Type: image/svg+xml; charset=utf-8' );
            header( 'Cache-Control: public, max-age=31536000, immutable' );
            header( 'X-Content-Type-Options: nosniff' );
        }
        echo self::svg( $initial, $hue ); // phpcs:ignore WordPress.Security.EscapeOutput -- built from a validated letter, escaped in svg()
        exit;
    }

    /**
     * Only one letter or digit is ever drawn; anything else becomes "?".
     */
    public static function clean_initial( $value ) {
        $value = (string) $value;
        return ( strlen( $value ) <= 24 && preg_match( '/^(?:[\p{L}\p{N}]\p{M}*){1,2}$/u', $value ) ) ? $value : '?';
    }

    public static function clean_hue( $value ) {
        return ( is_numeric( $value ) && (int) $value >= 0 && (int) $value < 360 ) ? (int) $value : 0;
    }

    /**
     * The circle: a fixed template, the letter escaped.
     */
    public static function svg( $initial, $hue ) {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">'
            . '<circle cx="32" cy="32" r="32" fill="hsl(' . (int) $hue . ',55%,45%)"/>'
            . '<text x="32" y="32" dy=".35em" text-anchor="middle" fill="#fff" font-size="24" font-weight="600"'
            . ' font-family="-apple-system,BlinkMacSystemFont,\'Segoe UI\',Tahoma,sans-serif">'
            . htmlspecialchars( (string) $initial, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</text></svg>';
    }

    /**
     * Display name and a stable colour seed for whatever get_avatar() got.
     *
     * @return array{0:string,1:string} [ name, seed ]
     */
    public static function identify( $id_or_email ) {
        $user = null; $email = ''; $name = '';
        if ( $id_or_email instanceof WP_Comment ) {
            $name  = (string) $id_or_email->comment_author;
            $email = (string) $id_or_email->comment_author_email;
            if ( ! empty( $id_or_email->user_id ) ) $user = get_userdata( (int) $id_or_email->user_id );
        } elseif ( $id_or_email instanceof WP_User ) {
            $user = $id_or_email;
        } elseif ( $id_or_email instanceof WP_Post ) {
            $user = get_userdata( (int) $id_or_email->post_author );
        } elseif ( is_numeric( $id_or_email ) ) {
            $user = get_userdata( (int) $id_or_email );
        } elseif ( is_string( $id_or_email ) ) {
            $email = $id_or_email;
            $user  = get_user_by( 'email', $id_or_email ) ?: null;
        }
        if ( $user ) {
            $name  = (string) ( $user->display_name !== '' ? $user->display_name : $user->user_login );
            $email = (string) $user->user_email;
        }
        if ( trim( $name ) === '' ) {
            $name = (string) strstr( $email . '@', '@', true );
        }
        return [ $name, strtolower( $email !== '' ? $email : $name ) ];
    }

    /**
     * Two letters for the circle, upper-cased: first and last word's first
     * letter ("Somchai Jaidee" → SJ, "สมชาย ใจดี" → สจ), or the first two
     * letters of a single word ("John" → JO, "นิดา" → นด). Thai vowels and
     * tone marks never count as letters (เ แ โ ใ ไ, า, ิ …), so "เกศินี"
     * gives กศ. "?" when nothing usable is left.
     */
    public static function initials( $name ) {
        $words = preg_split( '/[^\p{L}\p{M}\p{N}]+/u', (string) $name, -1, PREG_SPLIT_NO_EMPTY );
        $letters = [];
        foreach ( (array) $words as $word ) {
            // Only base letters: drop combining marks and every Thai vowel/tone sign.
            $base = preg_replace( '/[\p{M}\x{0E30}-\x{0E3A}\x{0E40}-\x{0E4E}]+/u', '', $word );
            if ( $base !== '' && preg_match_all( '/[\p{L}\p{N}]/u', $base, $m ) ) {
                $letters[] = $m[0];
            }
        }
        if ( ! $letters ) {
            return '?';
        }
        $pick = count( $letters ) > 1
            ? $letters[0][0] . end( $letters )[0]
            : implode( '', array_slice( $letters[0], 0, 2 ) );
        return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $pick, 'UTF-8' ) : strtoupper( $pick );
    }
}
