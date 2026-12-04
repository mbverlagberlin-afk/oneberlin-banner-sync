<?php
/**
 * Plugin Name: OneBerlin Banner-Sync
 * Description: Eigenständiges Plugin: holt Awin-Partner und aktuelle Angebote automatisch und zeigt sie als Werbebanner und verteilt sie per Shortcode und automatischer Platzierung auf der Seite.
 * Version: 1.0.0
 * Author: OneBerlin Media
 * Text Domain: oneberlin-banner-sync
 * License: GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OBBS_VERSION', '1.0.0' );
define( 'OBBS_CPT', 'obbs_banner' );
define( 'OBBS_OPT', 'obbs_settings' );
define( 'OBBS_CRON', 'obbs_daily_sync' );

/* ---------- Einstellungen ---------- */

function obbs_defaults() {
	return array(
		'awin_publisher_id' => '',
		'awin_token'        => '',
		'auto_after_para'   => 3,
		'auto_size'         => '',
		'auto_end'          => 1,
		'auto_footer'       => 1,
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

/* ---------- Ausgabe ---------- */

/**
 * Liefert Banner-IDs. size = "300x250" | "card" | ""; source = awin|partnershop|"".
 */
function obbs_get_banners( $size = '', $source = '', $merchant = '', $count = 1 ) {
	$mq = array( 'relation' => 'AND' );
	if ( $size ) {
		$mq[] = array( 'key' => '_obbs_size', 'value' => $size );
	}
	if ( $source ) {
		$mq[] = array( 'key' => '_obbs_source', 'value' => $source );
	}
	if ( $merchant ) {
		$mq[] = array( 'key' => '_obbs_merchant', 'value' => $merchant, 'compare' => 'LIKE' );
	}
	return get_posts( array(
		'post_type'      => OBBS_CPT,
		'post_status'    => 'publish',
		'orderby'        => 'rand',
		'posts_per_page' => max( 1, (int) $count ),
		'meta_query'     => $mq,
		'fields'         => 'ids',
	) );
}

function obbs_render( $id ) {
	$link = get_post_meta( $id, '_obbs_link', true );
	$img  = get_post_meta( $id, '_obbs_image', true );
	$type = get_post_meta( $id, '_obbs_type', true );
	$name = get_post_meta( $id, '_obbs_merchant', true ) ?: get_the_title( $id );
	if ( ! $link ) {
		return '';
	}
	$a = '<a href="' . esc_url( $link ) . '" target="_blank" rel="sponsored noopener nofollow">';
	if ( 'image' === $type && $img ) {
		$body = $a . '<img src="' . esc_url( $img ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" style="max-width:100%;height:auto"></a>';
	} else {
		$body = '<div style="display:flex;align-items:center;gap:14px;padding:14px 16px;border:1px solid #dfe5ef;border-radius:12px;background:#fff">'
			. ( $img ? $a . '<img src="' . esc_url( $img ) . '" alt="' . esc_attr( $name ) . '" loading="lazy" style="width:72px;height:72px;object-fit:contain"></a>' : '' )
			. '<div><strong>' . esc_html( $name ) . '</strong><br>' . $a . 'Zum Angebot &rarr;</a></div></div>';
	}
	return '<div class="obbs-banner" style="margin:1.5em 0;text-align:center">' . $body
		. '<div style="font-size:11px;color:#6b7686;margin-top:4px">Werbung</div></div>';
}

add_shortcode( 'oneberlin_banner', function ( $atts ) {
	$a   = shortcode_atts( array( 'size' => '', 'source' => '', 'merchant' => '', 'count' => 1 ), $atts );
	$out = '';
	foreach ( obbs_get_banners( $a['size'], $a['source'], $a['merchant'], $a['count'] ) as $id ) {
		$out .= obbs_render( $id );
	}
	return $out;
} );

add_filter( 'the_content', function ( $content ) {
	if ( is_admin() || ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$n    = (int) obbs_opt( 'auto_after_para' );
	$size = obbs_opt( 'auto_size' );
	if ( $n > 0 ) {
		$parts = explode( '</p>', $content );
		if ( count( $parts ) > $n + 1 ) {
			$ids = obbs_get_banners( $size );
			if ( $ids ) {
				$out  = '';
				$last = count( $parts ) - 1;
				foreach ( $parts as $i => $part ) {
					$out .= $part . ( $i < $last ? '</p>' : '' );
					if ( $i === $n - 1 ) {
						$out .= obbs_render( $ids[0] );
					}
				}
				$content = $out;
			}
		}
	}
	if ( obbs_opt( 'auto_end' ) ) {
		$ids = obbs_get_banners( $size );
		if ( $ids ) {
			$content .= obbs_render( $ids[0] );
		}
	}
	return $content;
}, 20 );

add_action( 'wp_footer', function () {
	if ( is_admin() || ! obbs_opt( 'auto_footer' ) ) {
		return;
	}
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
		return;
	}
	$ids = obbs_get_banners( obbs_opt( 'auto_size' ) );
	if ( $ids ) {
		echo '<div class="obbs-footer" style="max-width:760px;margin:0 auto;padding:12px 16px">' . obbs_render( $ids[0] ) . '</div>';
	}
} );

add_action( 'init', function () {
	if ( wp_doing_ajax() || is_admin() || get_transient( 'obbs_boot' ) ) {
		return;
	}
	set_transient( 'obbs_boot', 1, 6 * HOUR_IN_SECONDS );
	if ( ! wp_next_scheduled( OBBS_CRON ) ) {
		wp_schedule_event( time() + 60, 'daily', OBBS_CRON );
	}
	if ( ! obbs_get_banners( '', '', '', 1 ) ) {
		obbs_sync_all();
	}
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
			foreach ( array( 'awin_publisher_id', 'awin_token', 'auto_size' ) as $k ) {
				$o[ $k ] = sanitize_text_field( wp_unslash( $_POST[ $k ] ?? '' ) );
			}
			$o['auto_after_para'] = absint( $_POST['auto_after_para'] ?? 0 );
			$o['auto_end']        = empty( $_POST['auto_end'] ) ? 0 : 1;
			$o['auto_footer']     = empty( $_POST['auto_footer'] ) ? 0 : 1;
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
	echo '<h2>Automatische Platzierung</h2><table class="form-table">';
	echo '<tr><th>Nach Absatz Nr.</th><td><input type="number" min="0" name="auto_after_para" value="' . esc_attr( $o['auto_after_para'] ) . '"> (0 = aus)</td></tr>';
	echo '<tr><th>Am Beitragsende</th><td><input type="checkbox" name="auto_end" value="1"' . checked( $o['auto_end'], 1, false ) . '></td></tr>';
	echo '<tr><th>Vor dem Seitenende (alle Seiten)</th><td><input type="checkbox" name="auto_footer" value="1"' . checked( $o['auto_footer'], 1, false ) . '></td></tr>';
	echo '<tr><th>Größe</th><td><input name="auto_size" value="' . esc_attr( $o['auto_size'] ) . '" placeholder="z.B. 300x250 oder card"></td></tr></table>';
	echo '<p><button class="button button-primary" name="obbs_action" value="save">Speichern</button> ';
	echo '<button class="button" name="obbs_action" value="sync">Jetzt synchronisieren</button></p>';
	echo '<h2>Awin-Banner-Codes importieren</h2><p>Banner-Codes aus Awin (Creatives) einfügen oder CSV hochladen.</p>';
	echo '<p><input name="merchant" placeholder="Händlername"></p><p><textarea name="codes" rows="6" class="large-text"></textarea></p>';
	echo '<p><input type="file" name="csv" accept=".csv"></p><p><button class="button" name="obbs_action" value="codes">Importieren</button></p>';
	echo '<p>Shortcode: <code>[oneberlin_banner size="300x250" source="awin" count="1"]</code></p></form></div>';
}
