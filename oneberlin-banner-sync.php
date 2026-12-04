<?php
/**
 * Plugin Name: OneBerlin Banner-Sync
 * Description: Eigenständiges Plugin: holt Awin-Partner und aktuelle Angebote automatisch und zeigt sie als Werbebanner und verteilt sie per Shortcode und automatischer Platzierung auf der Seite.
 * Version: 3.0.0
 * Author: OneBerlin Media
 * Text Domain: oneberlin-banner-sync
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OBBS_VERSION', '3.0.0' );
define( 'OBBS_CPT', 'obbs_banner' );
define( 'OBBS_OPT', 'obbs_settings' );
define( 'OBBS_CRON', 'obbs_daily_sync' );

/* ---------- Aktionen / Verkaufstage ---------- */

function obbs_events() {
	return array(
		'weihnachten' => array( 'Weihnachten', '11-20', '12-26', 'weihnacht christmas xmas geschenk gift advent adventskalender santa festive winter deko', '#b91c1c', '🎄 Weihnachts-Angebot' ),
		'blackfriday' => array( 'Black Friday / Cyber Week', '11-15', '12-02', 'black friday cyber deal rabatt sale gutschein voucher', '#111827', '🏷️ Black-Friday-Deal' ),
		'singles'     => array( 'Singles Day', '11-01', '11-11', 'singles day deal sale rabatt', '#be185d', '💝 Singles-Day-Deal' ),
		'halloween'   => array( 'Halloween', '10-10', '10-31', 'halloween kostüm grusel süßigkeiten', '#c2410c', '🎃 Halloween-Aktion' ),
		'schule'      => array( 'Schulstart', '08-10', '09-15', 'schule schulstart rucksack laptop school', '#1d4ed8', '🎒 Schulstart-Angebot' ),
		'sommer'      => array( 'Sommer-Sale', '07-01', '08-31', 'sommer summer urlaub reise sale outdoor', '#0891b2', '☀️ Sommer-Angebot' ),
		'muttertag'   => array( 'Mutter-/Vatertag', '04-28', '05-14', 'muttertag vatertag mutter vater geschenk blumen', '#7c3aed', '💐 Muttertags-Idee' ),
		'ostern'      => array( 'Ostern', '03-20', '04-20', 'ostern easter ei hase frühling', '#16a34a', '🐣 Oster-Angebot' ),
		'valentin'    => array( 'Valentinstag', '01-28', '02-14', 'valentin liebe love blumen schmuck geschenk', '#e11d48', '❤️ Valentinstags-Idee' ),
		'neujahr'     => array( 'Neujahr / Silvester', '12-27', '01-08', 'silvester neujahr new year fitness vorsatz sale', '#0f766e', '🎆 Neujahrs-Angebot' ),
	);
}

/** Aktive Aktionen: im Kalenderfenster oder erzwungen. */
function obbs_active_events() {
	$all   = obbs_events();
	$on    = (array) obbs_opt( 'events' );
	$force = obbs_opt( 'force_event' );
	$today = current_time( 'm-d' );
	$out   = array();
	foreach ( $all as $k => $e ) {
		if ( $force && $force === $k ) {
			$out[ $k ] = $e;
			continue;
		}
		if ( $force || ! in_array( $k, $on, true ) ) {
			continue;
		}
		$in = $e[1] <= $e[2] ? ( $today >= $e[1] && $today <= $e[2] ) : ( $today >= $e[1] || $today <= $e[2] );
		if ( $in ) {
			$out[ $k ] = $e;
		}
	}
	return $out;
}

/* ---------- Einstellungen ---------- */

function obbs_defaults() {
	return array(
		'awin_publisher_id' => '',
		'awin_token'        => '',
		'auto_after_para'   => 3,
		'auto_size'         => '',
		'auto_end'          => 1,
		'auto_footer'       => 1,
		'blocklist'         => '',
		'cards'             => 0,
		'auto_popup'        => 1,
		'auto_sticky'       => 1,
		'auto_sky'          => 1,
		'events'            => array_keys( obbs_events() ),
		'force_event'       => '',
	);
}

function obbs_opt( $key = null ) {
	$o = wp_parse_args( get_option( OBBS_OPT, array() ), obbs_defaults() );
	return null === $key ? $o : ( $o[ $key ] ?? '' );
}

/* ---------- Banner-Typ ---------- */

add_action( 'init', function () {
	register_post_type( OBBS_CPT, array(
		'labels'       => array( 'name' => 'Banner-Sync', 'singular_name' => 'Banner' ),
		'public'       => false,
		'show_ui'      => true,
		'show_in_menu' => 'tools.php',
		'supports'     => array( 'title' ),
		'menu_icon'    => 'dashicons-megaphone',
		'capability_type' => 'post',
	) );
} );

/**
 * Legt ein Banner an oder aktualisiert es (eindeutig über uid).
 */
function obbs_upsert( $uid, $title, $meta ) {
	$found = get_posts( array(
		'post_type'      => OBBS_CPT,
		'post_status'    => 'any',
		'meta_key'       => '_obbs_uid',
		'meta_value'     => $uid,
		'fields'         => 'ids',
		'posts_per_page' => 1,
	) );
	$args = array( 'post_type' => OBBS_CPT, 'post_status' => 'publish', 'post_title' => $title );
	if ( $found ) {
		$args['ID'] = $found[0];
		$id         = wp_update_post( $args );
	} else {
		$id = wp_insert_post( $args );
	}
	if ( ! $id || is_wp_error( $id ) ) {
		return 0;
	}
	update_post_meta( $id, '_obbs_uid', $uid );
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, '_obbs_' . $k, $v );
	}
	return $id;
}

/* ---------- Quelle 1: Awin-API (Programme, Logos, Tracking-Links) ---------- */

function obbs_publisher_id() {
	$pid = trim( obbs_opt( 'awin_publisher_id' ) );
	if ( $pid ) {
		return $pid;
	}
	global $wpdb;
	$rows = $wpdb->get_results( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE '%awin%' LIMIT 50" );
	foreach ( (array) $rows as $r ) {
		$v = maybe_unserialize( $r->option_value );
		$flat = is_array( $v ) ? $v : array( 'x' => $v );
		array_walk_recursive( $flat, function ( $val, $key ) use ( &$pid ) {
			if ( ! $pid && is_scalar( $val ) && preg_match( '/publisher|pub_?id|^aid$/i', (string) $key ) && preg_match( '/^\d{4,8}$/', (string) $val ) ) {
				$pid = (string) $val;
			}
		} );
		if ( $pid ) {
			break;
		}
	}
	return $pid;
}

function obbs_token() {
	$t = trim( obbs_opt( 'awin_token' ) );
	if ( $t ) {
		return $t;
	}
	$pid = obbs_publisher_id();
	global $wpdb;
	$rows = $wpdb->get_results( "SELECT option_value FROM {$wpdb->options} WHERE option_name LIKE '%awin%' OR option_name LIKE '%obps%' OR option_name LIKE '%onevergleich%' LIMIT 80" );
	$cands = array();
	foreach ( (array) $rows as $r ) {
		$v    = maybe_unserialize( $r->option_value );
		$flat = is_array( $v ) ? $v : array( 'x' => $v );
		array_walk_recursive( $flat, function ( $val, $key ) use ( &$cands ) {
			if ( is_string( $val ) && preg_match( '/token|api_?key|oauth/i', (string) $key ) && preg_match( '/^[A-Za-z0-9\-_.]{20,}$/', $val ) ) {
				$cands[] = $val;
			}
		} );
	}
	foreach ( array_unique( $cands ) as $c ) {
		$res = wp_remote_get( 'https://api.awin.com/accounts', array( 'timeout' => 15, 'headers' => array( 'Authorization' => 'Bearer ' . $c ) ) );
		if ( ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res ) ) {
			$o              = obbs_opt();
			$o['awin_token'] = $c;
			update_option( OBBS_OPT, $o );
			return $c;
		}
	}
	return '';
}

function obbs_sync_awin() {
	$pid   = obbs_publisher_id();
	$token = obbs_token();
	if ( ! $pid || ! $token ) {
		return array( 'ok' => false, 'msg' => 'Awin-Publisher-ID oder API-Token fehlt.' );
	}
	$res = wp_remote_get(
		'https://api.awin.com/publishers/' . rawurlencode( $pid ) . '/programmes?relationship=joined',
		array( 'timeout' => 30, 'headers' => array( 'Authorization' => 'Bearer ' . $token ) )
	);
	if ( is_wp_error( $res ) ) {
		return array( 'ok' => false, 'msg' => $res->get_error_message() );
	}
	if ( 200 !== wp_remote_retrieve_response_code( $res ) ) {
		return array( 'ok' => false, 'msg' => 'Awin antwortet mit HTTP ' . wp_remote_retrieve_response_code( $res ) );
	}
	$list = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $list ) ) {
		return array( 'ok' => false, 'msg' => 'Unerwartete Antwort von Awin.' );
	}
	$n = 0;
	foreach ( $list as $p ) {
		if ( empty( $p['id'] ) || empty( $p['clickThroughUrl'] ) ) {
			continue;
		}
		$n += obbs_upsert( 'awin-prog-' . $p['id'], sanitize_text_field( $p['name'] ?? 'Awin' ), array(
			'source'   => 'awin',
			'type'     => 'card',
			'merchant' => sanitize_text_field( $p['name'] ?? '' ),
			'link'     => esc_url_raw( $p['clickThroughUrl'] ),
			'image'    => esc_url_raw( $p['logoUrl'] ?? '' ),
			'size'     => 'card',
			'text'     => sanitize_text_field( $p['primarySector'] ?? '' ),
		) ) ? 1 : 0;
	}
	$m = 0;
	$pr = wp_remote_post(
		'https://api.awin.com/publisher/' . rawurlencode( $pid ) . '/promotions',
		array(
			'timeout' => 30,
			'headers' => array( 'Authorization' => 'Bearer ' . $token, 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'filters' => array( 'membership' => 'joined', 'status' => 'active' ), 'pagination' => array( 'page' => 1, 'pageSize' => 100 ) ) ),
		)
	);
	if ( ! is_wp_error( $pr ) && 200 === wp_remote_retrieve_response_code( $pr ) ) {
		$pd = json_decode( wp_remote_retrieve_body( $pr ), true );
		foreach ( (array) ( $pd['data'] ?? array() ) as $o ) {
			$link = $o['urlTracking'] ?? ( $o['url'] ?? '' );
			if ( empty( $o['promotionId'] ) || ! $link ) {
				continue;
			}
			$adv = $o['advertiser'] ?? array();
			$m  += obbs_upsert( 'awin-promo-' . $o['promotionId'], sanitize_text_field( $o['title'] ?? 'Angebot' ), array(
				'source'   => 'awin',
				'type'     => 'card',
				'merchant' => sanitize_text_field( ( $adv['name'] ?? '' ) . ': ' . ( $o['title'] ?? '' ) ),
				'link'     => esc_url_raw( $link ),
				'image'    => esc_url_raw( $adv['logoUrl'] ?? '' ),
				'size'     => 'card',
				'text'     => sanitize_text_field( wp_strip_all_tags( ( $o['description'] ?? '' ) . ' ' . ( $o['voucher']['code'] ?? '' ) ) ),
				'promo'    => 1,
			) ) ? 1 : 0;
		}
	}
	return array( 'ok' => true, 'msg' => $n . ' Awin-Partner und ' . $m . ' Angebote synchronisiert.' );
}

/* ---------- Quelle 2: Awin-Banner-Codes (aus Awin-Oberfläche einfügen / CSV) ---------- */

function obbs_import_awin_codes( $raw, $merchant = '' ) {
	$n = 0;
	if ( ! preg_match_all( '#<a\s[^>]*href=["\']([^"\']+)["\'][^>]*>\s*<img\s[^>]*src=["\']([^"\']+)["\'][^>]*>#is', $raw, $m, PREG_SET_ORDER ) ) {
		return 0;
	}
	foreach ( $m as $hit ) {
		$link = esc_url_raw( html_entity_decode( $hit[1] ) );
		$img  = esc_url_raw( html_entity_decode( $hit[2] ) );
		$w    = $h = 0;
		if ( preg_match( '#width=["\']?(\d+)#i', $hit[0], $mw ) ) {
			$w = (int) $mw[1];
		}
		if ( preg_match( '#height=["\']?(\d+)#i', $hit[0], $mh ) ) {
			$h = (int) $mh[1];
		}
		if ( ! $w && preg_match( '#(\d{2,4})x(\d{2,4})#', $img, $ms ) ) {
			$w = (int) $ms[1];
			$h = (int) $ms[2];
		}
		$n += obbs_upsert( 'awin-code-' . md5( $link . $img ), ( $merchant ?: 'Awin' ) . ' ' . ( $w ? "{$w}x{$h}" : 'Banner' ), array(
			'source'   => 'awin',
			'type'     => 'image',
			'merchant' => sanitize_text_field( $merchant ),
			'link'     => $link,
			'image'    => $img,
			'size'     => $w ? "{$w}x{$h}" : '',
		) ) ? 1 : 0;
	}
	return $n;
}

function obbs_import_awin_csv( $path ) {
	$n = 0;
	$fh = fopen( $path, 'r' );
	if ( ! $fh ) {
		return 0;
	}
	$sep = ';';
	$first = fgets( $fh );
	if ( false !== $first && substr_count( $first, ',' ) > substr_count( $first, ';' ) ) {
		$sep = ',';
	}
	rewind( $fh );
	while ( false !== ( $row = fgetcsv( $fh, 0, $sep ) ) ) {
		$n += obbs_import_awin_codes( implode( ' ', $row ) );
	}
	fclose( $fh );
	return $n;
}

function obbs_sync_all() {
	$out = array();
	$out[] = obbs_sync_awin()['msg'];
	return $out;
}

add_action( OBBS_CRON, 'obbs_sync_all' );
register_activation_hook( __FILE__, function () {
	if ( ! wp_next_scheduled( OBBS_CRON ) ) {
		wp_schedule_event( time() + 300, 'daily', OBBS_CRON );
	}
} );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( OBBS_CRON );
} );

/* ---------- Original-Banner aus Awin (Datei data/banners.txt) ---------- */

function obbs_import_data() {
	$f = __DIR__ . '/data/banners.txt';
	if ( ! is_readable( $f ) ) {
		return 0;
	}
	$hash = md5_file( $f ) . OBBS_VERSION;
	if ( get_option( 'obbs_data_hash' ) === $hash ) {
		return 0;
	}
	$pub  = obbs_publisher_id() ?: '3101188';
	$adv  = array();
	$seen = array();
	$n    = 0;
	foreach ( file( $f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
		if ( '#' === $line[0] ) {
			$p = explode( '|', substr( $line, 1 ) );
			if ( count( $p ) >= 3 ) {
				$adv[ $p[0] ] = array( $p[1], $p[2] );
			}
			continue;
		}
		$p = explode( '|', $line );
		if ( count( $p ) < 7 ) {
			continue;
		}
		list( $id, $a, $w, $h, $img, $title, $target ) = $p;
		if ( ! preg_match( '#^https?://#', $img ) ) {
			$img = 'https://a1.awin1.com/ads/awin/' . $img;
		}
		$link = 'https://www.awin1.com/cread.php?awinmid=' . (int) $a . '&awinaffid=' . rawurlencode( $pub ) . '&clickref=obbs&ued=' . rawurlencode( 'https://' . $target );
		$name = $adv[ $a ][0] ?? $title;
		$uid  = 'awin-cr-' . (int) $id;
		$seen[] = $uid;
		$n += obbs_upsert( $uid, sanitize_text_field( $title ), array(
			'source'   => 'awin',
			'type'     => 'image',
			'merchant' => sanitize_text_field( $name ),
			'link'     => esc_url_raw( $link ),
			'image'    => esc_url_raw( $img ),
			'size'     => (int) $w . 'x' . (int) $h,
			'w'        => (int) $w,
			'h'        => (int) $h,
			'adv'      => (int) $a,
			'text'     => sanitize_text_field( $title . ' ' . ( $adv[ $a ][1] ?? '' ) . ' ' . $target ),
			'creative' => 1,
		) ) ? 1 : 0;
	}
	foreach ( get_posts( array( 'post_type' => OBBS_CPT, 'post_status' => 'any', 'posts_per_page' => 1000, 'fields' => 'ids', 'meta_key' => '_obbs_creative', 'meta_value' => 1 ) ) as $pid ) {
		if ( ! in_array( get_post_meta( $pid, '_obbs_uid', true ), $seen, true ) ) {
			wp_delete_post( $pid, true );
		}
	}
	update_option( 'obbs_data_hash', $hash );
	delete_transient( 'obbs_pool' );
	return $n;
}

/* ---------- Ausgabe: Original-Banner, themenpassend, jeder Anbieter pro Seite einmal ---------- */

$GLOBALS['obbs_shown'] = array();

function obbs_bucket( $w, $h ) {
	if ( $w < 150 || $h < 40 ) {
		return '';
	}
	$r = $w / max( 1, $h );
	if ( $r >= 2.2 ) {
		return 'wide';
	}
	if ( $h >= 450 && $r <= 0.6 ) {
		return 'sky';
	}
	return $r >= 0.6 && $r <= 2.2 ? 'box' : '';
}

function obbs_pool() {
	$pool = get_transient( 'obbs_pool' );
	if ( false !== $pool ) {
		return $pool;
	}
	$pool = array();
	$has  = false;
	foreach ( get_posts( array( 'post_type' => OBBS_CPT, 'post_status' => 'publish', 'posts_per_page' => 1000, 'fields' => 'ids' ) ) as $id ) {
		$cr = (int) get_post_meta( $id, '_obbs_creative', true );
		$m  = get_post_meta( $id, '_obbs_merchant', true );
		$kw = strtolower( $m . ' ' . get_the_title( $id ) . ' ' . get_post_meta( $id, '_obbs_text', true ) );
		$bl = trim( (string) obbs_opt( 'blocklist' ) );
		if ( $bl ) {
			foreach ( array_filter( array_map( 'trim', explode( ',', strtolower( $bl ) ) ) ) as $w ) {
				if ( false !== strpos( $kw, $w ) ) {
					continue 2;
				}
			}
		}
		$w = (int) get_post_meta( $id, '_obbs_w', true );
		$h = (int) get_post_meta( $id, '_obbs_h', true );
		$has = $has || $cr;
		$pool[] = array(
			'id'     => $id,
			'brand'  => $cr ? 'adv' . (int) get_post_meta( $id, '_obbs_adv', true ) : strtolower( preg_replace( '/:.*/', '', $m ) ),
			'kw'     => $kw,
			'promo'  => (int) get_post_meta( $id, '_obbs_promo', true ),
			'cr'     => $cr,
			'bucket' => $cr ? obbs_bucket( $w, $h ) : 'card',
			'h'      => $h,
			'w'      => $w,
		);
	}
	if ( $has && ! obbs_opt( 'cards' ) ) {
		$pool = array_values( array_filter( $pool, function ( $b ) {
			return $b['cr'];
		} ) );
	}
	set_transient( 'obbs_pool', $pool, HOUR_IN_SECONDS );
	return $pool;
}

function obbs_context() {
	static $ctx = null;
	if ( null !== $ctx ) {
		return $ctx;
	}
	$t = '';
	if ( is_singular() ) {
		$p = get_queried_object();
		$t = get_the_title( $p ) . ' ' . wp_strip_all_tags( (string) $p->post_content );
		foreach ( get_object_taxonomies( $p->post_type ) as $tax ) {
			$names = wp_get_post_terms( $p->ID, $tax, array( 'fields' => 'names' ) );
			if ( ! is_wp_error( $names ) ) {
				$t .= ' ' . implode( ' ', $names );
			}
		}
	} elseif ( is_archive() || is_search() ) {
		$t = wp_strip_all_tags( get_the_archive_title() . ' ' . get_search_query() );
	}
	$t   = strtolower( $t );
	$map = array(
		'reise|urlaub|hotel|flug|ferien|stadt|berlin'        => 'reise urlaub travel esim',
		'mode|kleidung|schuh|jacke|shirt|style'              => 'mode fashion schuhe',
		'technik|handy|laptop|computer|elektronik|smart|kamera|software|app' => 'technik electronics apple kamera computer',
		'haus|garten|küche|wohnen|möbel|deko'                => 'haus garten wohnen möbel deko',
		'essen|trinken|wein|kochen|rezept|lebensmittel|kaffee' => 'food trinken kaffee',
		'sport|fitness|lauf|outdoor'                         => 'sport outdoor freizeit',
		'auto|fahrrad|bahn|bvg|verkehr'                      => 'scooter e-bike verkehr mobilität',
		'gesundheit|beauty|pflege|kosmetik'                  => 'gesundheit beauty pflege kosmetik parfum',
		'geld|sparen|bank|versicherung|karte|konto'          => 'finanzen geld',
		'buch|musik|film|spiel|radio|streaming|lied'         => 'audio video mikrofon kamera',
		'schule|lernen|lehrer|bildung'                       => 'schule bildung lehrer',
	);
	foreach ( $map as $re => $add ) {
		if ( preg_match( '/' . $re . '/u', $t ) ) {
			$t .= ' ' . $add;
		}
	}
	$ctx = array_unique( array_filter( preg_split( '/[^\p{L}\p{N}]+/u', $t ), function ( $w ) {
		return strlen( $w ) >= 4;
	} ) );
	return $ctx;
}

/** Nächstes passendes Banner (Format: wide | box | sky | ''), jeder Anbieter nur einmal je Seite. */
function obbs_pick( $bucket = '', $max_h = 0, $min_w = 0 ) {
	$ctx    = obbs_context();
	$best   = array();
	$score  = -1;
	$events = obbs_active_events();
	$pool   = obbs_pool();
	if ( $events ) {
		$focus = array_values( array_filter( $pool, function ( $b ) use ( $events, $bucket, $max_h, $min_w ) {
			if ( ( $bucket && $b['bucket'] !== $bucket ) || ( $max_h && $b['h'] > $max_h ) || ( $min_w && $b['w'] < $min_w ) || in_array( $b['brand'], $GLOBALS['obbs_shown'], true ) ) {
				return false;
			}
			foreach ( $events as $e ) {
				foreach ( explode( ' ', $e[3] ) as $w ) {
					if ( strlen( $w ) >= 4 && false !== strpos( $b['kw'], $w ) ) {
						return true;
					}
				}
			}
			return false;
		} ) );
		if ( $focus ) {
			$pool = $focus;
		}
	}
	foreach ( $pool as $b ) {
		if ( ( $bucket && $b['bucket'] !== $bucket ) || ( $max_h && $b['h'] > $max_h ) || ( $min_w && $b['w'] < $min_w ) ) {
			continue;
		}
		if ( in_array( $b['brand'], $GLOBALS['obbs_shown'], true ) ) {
			continue;
		}
		$sc = $b['promo'];
		foreach ( obbs_active_events() as $e ) {
			foreach ( explode( ' ', $e[3] ) as $w ) {
				if ( strlen( $w ) >= 4 && false !== strpos( $b['kw'], $w ) ) {
					$sc += 4;
				}
			}
		}
		foreach ( $ctx as $w ) {
			if ( false !== strpos( $b['kw'], $w ) ) {
				$sc += 2;
			}
		}
		if ( $sc > $score ) {
			$score = $sc;
			$best  = array( $b );
		} elseif ( $sc === $score ) {
			$best[] = $b;
		}
	}
	if ( ! $best ) {
		return null;
	}
	$pick                    = $best[ array_rand( $best ) ];
	$GLOBALS['obbs_shown'][] = $pick['brand'];
	return $pick['id'];
}

function obbs_next( $bucket = '', $max_h = 0 ) {
	$id = obbs_pick( $bucket, $max_h );
	return $id ? obbs_render( $id ) : '';
}

function obbs_get_banners( $size = '', $source = '', $merchant = '', $count = 1 ) {
	$ids = array();
	for ( $i = 0; $i < max( 1, (int) $count ); $i++ ) {
		$id = obbs_pick( in_array( $size, array( 'wide', 'box', 'sky' ), true ) ? $size : '' );
		if ( $id ) {
			$ids[] = $id;
		}
	}
	return $ids;
}

function obbs_render( $id, $wrap = true, $cap_w = 0 ) {
	$link = get_post_meta( $id, '_obbs_link', true );
	$img  = get_post_meta( $id, '_obbs_image', true );
	$type = get_post_meta( $id, '_obbs_type', true );
	$name = get_post_meta( $id, '_obbs_merchant', true ) ?: get_the_title( $id );
	$text = get_post_meta( $id, '_obbs_text', true );
	if ( ! $link ) {
		return '';
	}
	$a = '<a href="' . esc_url( $link ) . '" target="_blank" rel="sponsored noopener nofollow">';
	if ( 'image' === $type && $img ) {
		$w   = (int) get_post_meta( $id, '_obbs_w', true );
		$bk  = obbs_bucket( $w, (int) get_post_meta( $id, '_obbs_h', true ) );
		$cap = array( 'wide' => 970, 'box' => 460, 'sky' => 300 );
		$mw  = $cap_w ? min( $w ?: $cap_w, $cap_w ) : min( $w ?: 460, $cap[ $bk ] ?? 460 );
		$body = $a . '<img src="' . esc_url( $img ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" style="display:block;margin:0 auto;width:100%;max-width:' . (int) $mw . 'px;height:auto;border-radius:6px"></a>';
	} else {
		$body = '<div style="display:flex;align-items:center;gap:16px;padding:18px 20px;border:2px solid #1d4ed8;border-radius:14px;background:#f5f8ff;text-align:left">'
			. ( $img ? $a . '<img src="' . esc_url( $img ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" style="width:88px;height:88px;object-fit:contain;background:#fff;border-radius:10px"></a>' : '' )
			. '<div><strong>' . esc_html( $name ) . '</strong>'
			. ( $text ? '<br><span style="font-size:.9em;color:#334155">' . esc_html( wp_trim_words( $text, 18 ) ) . '</span>' : '' )
			. '<br>' . $a . '<strong>Zum Angebot &rarr;</strong></a></div></div>';
	}
	$ribbon = '';
	$kw     = strtolower( $name . ' ' . get_the_title( $id ) . ' ' . $text );
	foreach ( obbs_active_events() as $e ) {
		foreach ( explode( ' ', $e[3] ) as $w ) {
			if ( strlen( $w ) >= 4 && false !== strpos( $kw, $w ) ) {
				$ribbon = '<div style="display:inline-block;background:' . esc_attr( $e[4] ) . ';color:#fff;font-weight:700;font-size:13px;padding:5px 14px;border-radius:999px 999px 0 0">' . esc_html( $e[5] ) . '</div>';
				break 2;
			}
		}
	}
	$inner = $ribbon . $body . '<div style="font-size:11px;color:#6b7686;margin-top:4px">Werbung</div>';
	return $wrap ? '<div class="obbs-banner" style="margin:1.8em auto;max-width:980px;text-align:center">' . $inner . '</div>' : $inner;
}

add_shortcode( 'oneberlin_banner', function ( $atts ) {
	$a   = shortcode_atts( array( 'count' => 1, 'format' => '' ), $atts );
	$out = '';
	foreach ( obbs_get_banners( $a['format'], '', '', $a['count'] ) as $id ) {
		$out .= obbs_render( $id );
	}
	return $out;
} );

function obbs_skip() {
	if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return true;
	}
	return function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() );
}

/* Oben, direkt unter dem Kopfbereich: breites Banner */
add_action( 'wp_body_open', function () {
	if ( ! obbs_skip() ) {
		echo obbs_next( 'wide' ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
} );

/* Im Inhalt: mittlere Banner alle N Blöcke bzw. Absätze, am Ende ein breites */
add_filter( 'the_content', function ( $content ) {
	if ( obbs_skip() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$n   = max( 2, (int) obbs_opt( 'auto_after_para' ) );
	$max = 6;
	if ( has_blocks( $content ) ) {
		$out = '';
		$c   = 0;
		$k   = 0;
		foreach ( parse_blocks( $content ) as $blk ) {
			$out .= serialize_block( $blk );
			if ( empty( $blk['blockName'] ) ) {
				continue;
			}
			if ( ++$c % $n === 0 && $k < $max ) {
				$h = obbs_next( 'box' );
				if ( $h ) {
					$out .= "\n<!-- wp:html -->" . $h . "<!-- /wp:html -->\n";
					$k++;
				}
			}
		}
		$content = $out;
	} else {
		$parts = explode( '</p>', $content );
		$last  = count( $parts ) - 1;
		$out   = '';
		$k     = 0;
		foreach ( $parts as $i => $part ) {
			$out .= $part . ( $i < $last ? '</p>' : '' );
			if ( $i < $last && ( $i + 1 ) % $n === 0 && $k < $max ) {
				$out .= obbs_next( 'box' );
				$k++;
			}
		}
		$content = $out;
	}
	return $content . obbs_next( 'wide' );
}, 8 );

/* Shop */
foreach ( array( 'woocommerce_before_shop_loop', 'woocommerce_after_shop_loop', 'woocommerce_after_single_product_summary' ) as $obbs_hook ) {
	add_action( $obbs_hook, function () {
		if ( ! obbs_skip() ) {
			echo obbs_next( 'box' ); // phpcs:ignore WordPress.Security.EscapeOutput
		}
	}, 25 );
}

/* Footer: Breites Banner, Klebeleiste, Seitenbanner, Pop-up */
add_action( 'wp_footer', function () {
	if ( obbs_skip() ) {
		return;
	}
	echo obbs_next( 'wide' ); // phpcs:ignore WordPress.Security.EscapeOutput
	$close = '<button type="button" class="obbs-x" aria-label="Schließen" style="position:absolute;top:-10px;right:-10px;width:28px;height:28px;border-radius:50%;border:0;background:#111;color:#fff;font-size:16px;line-height:28px;cursor:pointer">&times;</button>';
	if ( obbs_opt( 'auto_sticky' ) ) {
		$id = obbs_pick( 'wide', 100 );
		if ( $id ) {
			echo '<div class="obbs-sticky" data-k="sticky" style="position:fixed;left:0;right:0;bottom:0;z-index:9990;background:rgba(255,255,255,.96);box-shadow:0 -2px 12px rgba(0,0,0,.15);padding:6px 10px;display:none"><div style="position:relative;max-width:760px;margin:0 auto">' . $close . obbs_render( $id, false ) . '</div></div>'; // phpcs:ignore
		}
	}
	if ( obbs_opt( 'auto_sky' ) ) {
		$id = obbs_pick( 'sky' );
		if ( $id ) {
			echo '<div class="obbs-sky" data-k="sky" style="position:fixed;right:8px;top:120px;z-index:9980;width:160px;display:none"><div style="position:relative">' . $close . obbs_render( $id, false ) . '</div></div>'; // phpcs:ignore
		}
	}
	if ( obbs_opt( 'auto_popup' ) ) {
		$id = obbs_pick( 'box', 0, 450 ) ?: obbs_pick( 'box' );
		if ( $id ) {
			echo '<div class="obbs-pop" data-k="pop" role="dialog" aria-modal="true" style="position:fixed;inset:0;z-index:99999;background:rgba(10,18,40,.72);display:none;align-items:center;justify-content:center;padding:18px"><div style="position:relative;background:#fff;border-radius:16px;padding:26px 22px 16px;max-width:640px;width:100%;max-height:92vh;overflow:auto;text-align:center;box-shadow:0 20px 60px rgba(0,0,0,.45)">'
				. '<button type="button" class="obbs-x" aria-label="Schließen" style="position:absolute;top:8px;right:8px;width:40px;height:40px;border-radius:50%;border:0;background:#0f172a;color:#fff;font-size:24px;line-height:40px;cursor:pointer">&times;</button>'
				. obbs_render( $id, false, 600 )
				. '<div style="margin-top:10px"><a href="#" class="obbs-skip" style="font-size:13px;color:#475569">Nein danke, weiter zur Seite</a></div></div></div>'; // phpcs:ignore
		}
	}
	?>
<script>
(function(){
 function g(k){try{return localStorage.getItem('obbs_'+k)}catch(e){return null}}
 function s(k){try{localStorage.setItem('obbs_'+k,Date.now())}catch(e){}}
 function ok(k,ms){var t=g(k);return !t||Date.now()-t>ms;}
 document.querySelectorAll('[data-k]').forEach(function(el){
  var k=el.getAttribute('data-k'),x=el.querySelector('.obbs-x');
  function hide(){el.style.display='none';s(k);}
  if(x)x.addEventListener('click',hide);
  if(k==='pop'){el.addEventListener('click',function(e){if(e.target===el)hide();});var sk=el.querySelector('.obbs-skip');if(sk)sk.addEventListener('click',function(e){e.preventDefault();hide();});document.addEventListener('keydown',function(e){if(e.key==='Escape')hide();});
   if(ok(k,864e5)&&!sessionStorage.getItem('obbs_pop_s')){var shown=false;function show(){if(shown)return;shown=true;try{sessionStorage.setItem('obbs_pop_s','1')}catch(e){}el.style.display='flex';}
    var t0=Date.now();setTimeout(show,20000);
    window.addEventListener('scroll',function(){if(Date.now()-t0>6000&&(window.scrollY+innerHeight)/document.documentElement.scrollHeight>0.5)show();},{passive:true});
    document.addEventListener('mouseout',function(e){if(!e.relatedTarget&&e.clientY<5&&Date.now()-t0>6000)show();});}}
  else if(k==='sky'){if(ok(k,864e5)&&window.innerWidth>=1500)el.style.display='block';}
  else{if(ok(k,36e5))el.style.display='block';}
 });
})();
</script>
	<?php
}, 20 );

add_action( 'init', function () {
	if ( wp_doing_ajax() ) {
		return;
	}
	// Neue Banner-Datei oder neue Version: sofort einlesen.
	if ( get_option( 'obbs_ver' ) !== OBBS_VERSION . '-' . ( is_readable( __DIR__ . '/data/banners.txt' ) ? md5_file( __DIR__ . '/data/banners.txt' ) : '' ) ) {
		delete_transient( 'obbs_pool' );
		obbs_import_data();
		update_option( 'obbs_ver', OBBS_VERSION . '-' . ( is_readable( __DIR__ . '/data/banners.txt' ) ? md5_file( __DIR__ . '/data/banners.txt' ) : '' ) );
	}
	if ( is_admin() || get_transient( 'obbs_boot' ) ) {
		return;
	}
	set_transient( 'obbs_boot', 1, 6 * HOUR_IN_SECONDS );
	if ( ! wp_next_scheduled( OBBS_CRON ) ) {
		wp_schedule_event( time() + 60, 'daily', OBBS_CRON );
	}
	if ( ! obbs_pool() ) {
		obbs_sync_all();
		delete_transient( 'obbs_pool' );
	}
}, 99 );

add_action( OBBS_CRON, function () {
	delete_transient( 'obbs_pool' );
}, 99 );

/* ---------- Admin ---------- */

add_action( 'admin_menu', function () {
	add_management_page( 'Banner-Sync', 'Partner-Banner', 'manage_options', 'obbs', 'obbs_page' );
} );

function obbs_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$msgs = array();
	if ( isset( $_POST['obbs_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['obbs_nonce'] ) ), 'obbs' ) ) {
		$act = sanitize_key( $_POST['obbs_action'] ?? '' );
		if ( 'save' === $act ) {
			$o = obbs_opt();
			foreach ( array( 'awin_publisher_id', 'awin_token', 'auto_size', 'blocklist' ) as $k ) {
				$o[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) );
			}
			$o['auto_after_para'] = absint( $_POST['auto_after_para'] ?? 0 );
			$o['auto_end']        = empty( $_POST['auto_end'] ) ? 0 : 1;
			$o['auto_footer']     = empty( $_POST['auto_footer'] ) ? 0 : 1;
			foreach ( array( 'cards', 'auto_popup', 'auto_sticky', 'auto_sky' ) as $kk ) {
				$o[ $kk ] = empty( $_POST[ $kk ] ) ? 0 : 1;
			}
			$o['events']          = array_values( array_intersect( array_map( 'sanitize_key', (array) ( $_POST['events'] ?? array() ) ), array_keys( obbs_events() ) ) );
			$fe                   = sanitize_key( $_POST['force_event'] ?? '' );
			$o['force_event']     = isset( obbs_events()[ $fe ] ) ? $fe : '';
			update_option( OBBS_OPT, $o );
			$msgs[] = 'Gespeichert.';
		} elseif ( 'sync' === $act ) {
			$msgs = obbs_sync_all() ?: array( 'Keine Quelle eingerichtet.' );
		} elseif ( 'codes' === $act ) {
			$raw    = wp_unslash( $_POST['codes'] ?? '' );
			$msgs[] = obbs_import_awin_codes( $raw, sanitize_text_field( wp_unslash( $_POST['merchant'] ?? '' ) ) ) . ' Banner aus Codes importiert.';
			if ( ! empty( $_FILES['csv']['tmp_name'] ) ) {
				$msgs[] = obbs_import_awin_csv( $_FILES['csv']['tmp_name'] ) . ' Banner aus CSV importiert.';
			}
		}
	}
	$o  = obbs_opt();
	echo '<div class="wrap"><h1>Banner-Sync</h1>';
	foreach ( $msgs as $m ) {
		echo '<div class="notice notice-success"><p>' . esc_html( $m ) . '</p></div>';
	}
	echo '<form method="post" enctype="multipart/form-data">';
	wp_nonce_field( 'obbs', 'obbs_nonce' );
	echo '<h2>Awin</h2><table class="form-table">';
	echo '<tr><th>Publisher-ID</th><td><input name="awin_publisher_id" value="' . esc_attr( $o['awin_publisher_id'] ) . '"></td></tr>';
	echo '<tr><th>API-Token</th><td><input type="password" name="awin_token" value="' . esc_attr( $o['awin_token'] ) . '" class="regular-text"><p class="description">ui.awin.com/awin-api</p></td></tr></table>';
	echo '<h2>Aktionen &amp; Verkaufstage</h2><p>Angehakte Aktionen schalten sich im Kalenderfenster automatisch ein. Passende Angebote werden dann bevorzugt und gekennzeichnet.</p>';
	foreach ( obbs_events() as $k => $e ) {
		echo '<label style="display:block;margin:2px 0"><input type="checkbox" name="events[]" value="' . esc_attr( $k ) . '"' . checked( in_array( $k, (array) $o['events'], true ), true, false ) . '> ' . esc_html( $e[0] ) . ' <span style="color:#666">(' . esc_html( $e[1] . ' bis ' . $e[2] ) . ')</span></label>';
	}
	echo '<p>Jetzt erzwingen: <select name="force_event"><option value="">– nach Kalender –</option>';
	foreach ( obbs_events() as $k => $e ) {
		echo '<option value="' . esc_attr( $k ) . '"' . selected( $o['force_event'], $k, false ) . '>' . esc_html( $e[0] ) . '</option>';
	}
	echo '</select></p>';
	echo '<h2>Ausschluss (optional)</h2><p>Begriffe, kommagetrennt. Passende Anbieter werden nicht angezeigt. Standardmäßig ist nichts gesperrt.</p><p><input class="large-text" name="blocklist" value="' . esc_attr( $o['blocklist'] ) . '"></p>';
	echo '<h2>Automatische Platzierung</h2><table class="form-table">';
	echo '<tr><th>Nach Absatz Nr.</th><td><input type="number" min="0" name="auto_after_para" value="' . esc_attr( $o['auto_after_para'] ) . '"> (0 = aus)</td></tr>';
	echo '<tr><th>Am Beitragsende</th><td><input type="checkbox" name="auto_end" value="1"' . checked( $o['auto_end'], 1, false ) . '></td></tr>';
	echo '<tr><th>Pop-up (nach 12 s, 1x pro Tag)</th><td><input type="checkbox" name="auto_popup" value="1"' . checked( $o['auto_popup'], 1, false ) . '></td></tr>';
	echo '<tr><th>Klebeleiste unten</th><td><input type="checkbox" name="auto_sticky" value="1"' . checked( $o['auto_sticky'], 1, false ) . '></td></tr>';
	echo '<tr><th>Seitenbanner rechts (breite Bildschirme)</th><td><input type="checkbox" name="auto_sky" value="1"' . checked( $o['auto_sky'], 1, false ) . '></td></tr>';
	echo '<tr><th>Logo-Karten statt Banner erlauben</th><td><input type="checkbox" name="cards" value="1"' . checked( $o['cards'], 1, false ) . '></td></tr>';
	echo '<tr><th>Vor dem Seitenende (alle Seiten)</th><td><input type="checkbox" name="auto_footer" value="1"' . checked( $o['auto_footer'], 1, false ) . '></td></tr>';
	echo '<tr><th>Größe</th><td><input name="auto_size" value="' . esc_attr( $o['auto_size'] ) . '" placeholder="z.B. 300x250 oder card"></td></tr></table>';
	echo '<p><button class="button button-primary" name="obbs_action" value="save">Speichern</button> ';
	echo '<button class="button" name="obbs_action" value="sync">Jetzt synchronisieren</button></p>';
	echo '<h2>Awin-Banner-Codes importieren</h2><p>Banner-Codes aus Awin (Creatives) einfügen oder CSV hochladen.</p>';
	echo '<p><input name="merchant" placeholder="Händlername"></p><p><textarea name="codes" rows="6" class="large-text"></textarea></p>';
	echo '<p><input type="file" name="csv" accept=".csv"></p><p><button class="button" name="obbs_action" value="codes">Importieren</button></p>';
	echo '<p>Shortcode: <code>[oneberlin_banner size="300x250" source="awin" count="1"]</code></p></form></div>';
}
