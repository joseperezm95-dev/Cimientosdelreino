<?php
/**
 * Plugin Name: Cimientos del Reino — Mesa de juego
 * Description: Plataforma de la Hermandad: fichas, grimorios, iniciativa y compendio con acceso por Discord e invitación de la DM.
 * Version: 1.0.0
 */
if (!defined('ABSPATH')) { exit; }

if (!defined('CDR_VERSION')) {
define('CDR_VERSION', '1.0.0');
define('CDR_NS', 'cdr/v1');
define('CDR_DIR', plugin_dir_path(__FILE__) . 'assets/');
define('CDR_URL', plugin_dir_url(__FILE__) . 'assets/');
define('CDR_MAX_JSON', 2 * 1024 * 1024);

/* ------------------------------------------------------------------ roles y tipos */
add_action('init', function () {
	if (!get_role('cdr_jugador')) { add_role('cdr_jugador', 'Jugador (Cimientos)', array('read' => true, 'cdr_play' => true)); }
	if (!get_role('cdr_dm')) { add_role('cdr_dm', 'DM (Cimientos)', array('read' => true, 'cdr_play' => true, 'cdr_master' => true)); }
	$admin = get_role('administrator');
	if ($admin && !$admin->has_cap('cdr_master')) { $admin->add_cap('cdr_play'); $admin->add_cap('cdr_master'); }
	$base = array('public' => false, 'show_ui' => false, 'show_in_rest' => false, 'supports' => array('title', 'author'), 'rewrite' => false, 'query_var' => false);
	register_post_type('cdr_ficha', $base + array('label' => 'Fichas'));
	register_post_type('cdr_nota', $base + array('label' => 'Notas'));
	register_post_type('cdr_item', $base + array('label' => 'Biblioteca'));
});

function cdr_role($user_id = 0) {
	$u = $user_id ? get_userdata($user_id) : wp_get_current_user();
	if (!$u || !$u->exists()) { return ''; }
	if (user_can($u, 'cdr_master')) { return 'dm'; }
	if (user_can($u, 'cdr_play')) { return 'jugador'; }
	return '';
}
function cdr_is_dm() { return cdr_role() === 'dm'; }
function cdr_settings() { return wp_parse_args(get_option('cdr_settings', array()), array('client_id' => '', 'client_secret' => '')); }
function cdr_redirect_uri() { return rest_url(CDR_NS . '/discord/callback'); }
function cdr_user_public($u) {
	return array('id' => (int) $u->ID, 'name' => $u->display_name, 'avatar' => (string) get_user_meta($u->ID, 'cdr_avatar', true), 'role' => cdr_role($u->ID), 'camps' => cdr_role($u->ID) ? cdr_user_camps($u->ID) : array());
}
/* El navegador envía los datos comprimidos y en base64 ({z, gz}) para que los filtros del hosting
   (ModSecurity) no bloqueen el texto de hechizos y reglas. Aquí se decodifican antes de cada ruta. */
add_filter('rest_request_before_callbacks', function ($resp, $handler, $request) {
	if (strpos($request->get_route(), '/' . CDR_NS . '/') !== 0) { return $resp; }
	$z = $request->get_param('z');
	if (!is_string($z) || $z === '') { return $resp; }
	$bin = base64_decode($z, true);
	if ($bin === false) { return new WP_Error('cdr_json', 'Datos inválidos.', array('status' => 400)); }
	if ($request->get_param('gz')) { $bin = function_exists('gzdecode') ? @gzdecode($bin, CDR_MAX_JSON * 2) : false; }
	if ($bin === false || strlen($bin) > CDR_MAX_JSON * 2) { return new WP_Error('cdr_json', 'Datos inválidos o demasiado grandes.', array('status' => 400)); }
	$d = json_decode($bin, true);
	if (!is_array($d)) { return new WP_Error('cdr_json', 'Datos inválidos.', array('status' => 400)); }
	$url = $request->get_url_params();
	foreach ($d as $k => $v) { if (!array_key_exists($k, $url)) { $request->set_param($k, $v); } }
	$request->set_param('z', null);
	return $resp;
}, 10, 3);
function cdr_json_in($raw) {
	if (is_string($raw)) {
		if (strlen($raw) > CDR_MAX_JSON) { return new WP_Error('cdr_grande', 'Los datos son demasiado grandes.', array('status' => 413)); }
		$raw = json_decode($raw, true);
	}
	if (!is_array($raw)) { return new WP_Error('cdr_json', 'Datos inválidos.', array('status' => 400)); }
	$enc = wp_json_encode($raw);
	if ($enc === false || strlen($enc) > CDR_MAX_JSON) { return new WP_Error('cdr_grande', 'Los datos son demasiado grandes.', array('status' => 413)); }
	return $raw;
}
function cdr_post_json($p) { $d = json_decode((string) $p->post_content, true); return is_array($d) ? $d : array(); }
function cdr_save_post($type, $id, $author, $title, $data, $meta = array()) {
	$arr = array('post_type' => $type, 'post_status' => 'private', 'post_title' => wp_strip_all_tags(mb_substr((string) $title, 0, 180)), 'post_content' => wp_slash(wp_json_encode($data)), 'post_author' => (int) $author);
	if ($id) { $arr['ID'] = (int) $id; }
	kses_remove_filters();
	$r = $id ? wp_update_post($arr, true) : wp_insert_post($arr, true);
	kses_init_filters();
	if (is_wp_error($r)) { return $r; }
	foreach ($meta as $k => $v) { update_post_meta($r, $k, $v); }
	return (int) $r;
}

/* ------------------------------------------------------------------ refuerzos de seguridad del sitio */
/* La lista de usuarios de la API solo para quien puede administrarlos (evita mostrar el usuario de acceso). */
add_filter('rest_endpoints', function ($e) {
	if (current_user_can('list_users')) { return $e; }
	foreach (array_keys($e) as $route) { if (preg_match('#^/wp/v2/users#', $route)) { unset($e[$route]); } }
	return $e;
});
/* Bloquea /?author=N y las páginas de autor, que revelan el usuario de acceso. */
add_action('template_redirect', function () {
	if (is_author() || (isset($_GET['author']) && !is_admin())) { wp_safe_redirect(home_url('/'), 301); exit; }
}, 1);
add_filter('redirect_canonical', function ($url, $req) { return preg_match('/[?&]author=\d/i', (string) $req) ? false : $url; }, 10, 2);
/* Todo por https y sin anunciar la versión de PHP. */
add_action('init', function () {
	if (function_exists('header_remove')) { @header_remove('X-Powered-By'); }
	if (!is_ssl() && !defined('WP_CLI') && !wp_doing_cron() && isset($_SERVER['HTTP_HOST']) && strpos((string) home_url(), 'https://') === 0) {
		wp_safe_redirect('https://' . sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) . (isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/'), 301);
		exit;
	}
}, 0);
add_filter('xmlrpc_enabled', '__return_false');
add_filter('xmlrpc_methods', function () { return array(); });
add_filter('wp_headers', function ($h) { unset($h['X-Pingback']); return $h; });

/* ------------------------------------------------------------------ fuera del admin para jugadores */
add_action('admin_init', function () {
	if (wp_doing_ajax() || current_user_can('edit_posts')) { return; }
	if (cdr_role()) { wp_safe_redirect(home_url('/')); exit; }
});
add_filter('show_admin_bar', function ($show) { return current_user_can('edit_posts') ? $show : false; });

/* ------------------------------------------------------------------ invitaciones */
function cdr_invites() { $i = get_option('cdr_invites', array()); return is_array($i) ? $i : array(); }
function cdr_new_invite($role, $note = '') {
	$t = wp_generate_password(24, false, false);
	$all = cdr_invites();
	$all[$t] = array('role' => $role === 'dm' ? 'dm' : 'jugador', 'note' => sanitize_text_field($note), 'by' => get_current_user_id(), 'created' => time(), 'used_by' => 0, 'used_at' => 0);
	update_option('cdr_invites', $all, false);
	return $t;
}
function cdr_invite_link($t) { return add_query_arg('invitacion', rawurlencode($t), home_url('/unirse/')); }
/* ------------------------------------------------------------------ campañas */
function cdr_campanas() {
	$c = get_option('cdr_campanas', array());
	if (!is_array($c) || !$c) {
		$c = array('c1' => array('nombre' => 'Campaña principal', 'token' => wp_generate_password(20, false, false), 'creada' => time()));
		update_option('cdr_campanas', $c, false);
	}
	return $c;
}
function cdr_camp_default() { $c = cdr_campanas(); return (string) array_key_first($c); }
function cdr_camp_link($id) { $c = cdr_campanas(); return isset($c[$id]) ? add_query_arg('campana', rawurlencode($c[$id]['token']), home_url('/unirse/')) : ''; }
function cdr_camp_por_token($t) { foreach (cdr_campanas() as $id => $c) { if ($t !== '' && hash_equals($c['token'], $t)) { return (string) $id; } } return ''; }
function cdr_user_camps($uid) {
	if (cdr_role($uid) === 'dm') { return array_map('strval', array_keys(cdr_campanas())); }
	$m = get_user_meta($uid, 'cdr_camps', true);
	$all = cdr_campanas();
	$m = array_values(array_filter(array_map('strval', is_array($m) ? $m : array()), function ($x) use ($all) { return isset($all[$x]); }));
	return $m ?: array(cdr_camp_default());
}
function cdr_add_camp($uid, $cid) {
	$m = get_user_meta($uid, 'cdr_camps', true);
	$m = is_array($m) ? array_map('strval', $m) : array();
	if (!in_array($cid, $m, true)) { $m[] = $cid; }
	update_user_meta($uid, 'cdr_camps', array_values($m));
}
function cdr_ficha_camp($p) { $d = cdr_post_json($p); $c = isset($d['campana']) ? (string) $d['campana'] : ''; $all = cdr_campanas(); return isset($all[$c]) ? $c : cdr_camp_default(); }
function cdr_bloqueados() { $b = get_option('cdr_bloqueados', array()); return is_array($b) ? $b : array(); }
function cdr_combates() { $c = json_decode((string) get_option('cdr_combates', ''), true); if (!is_array($c)) { $c = array(); $old = json_decode((string) get_option('cdr_combate', ''), true); if (is_array($old)) { $c[cdr_camp_default()] = $old; } } return $c; }

/* La mesa tiene dos DM: el administrador (que vincula su Discord) y una DM invitada desde el escritorio. */
function cdr_dm_invitados() { return get_users(array('role' => 'cdr_dm', 'fields' => 'ID')); }
function cdr_dm_puesto_libre() { return count(cdr_dm_invitados()) < 1; }
function cdr_borrar_inv_dm_pendientes() {
	$all = cdr_invites();
	foreach ($all as $k => $i) { if ($i['role'] === 'dm' && empty($i['used_by'])) { unset($all[$k]); } }
	update_option('cdr_invites', $all, false);
}
function cdr_path() {
	$u = isset($_SERVER['REQUEST_URI']) ? (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_PATH) : '';
	$base = (string) wp_parse_url(home_url('/'), PHP_URL_PATH);
	if ($base && strpos($u, $base) === 0) { $u = substr($u, strlen($base)); }
	return trim($u, '/');
}

/* ------------------------------------------------------------------ REST */
add_action('rest_api_init', function () {
	$play = function () { return (bool) cdr_role(); };
	$dm = function () { return cdr_is_dm(); };
	$id_arg = array('id' => array('validate_callback' => function ($v) { return is_numeric($v); }));

	register_rest_route(CDR_NS, '/state', array('methods' => 'GET', 'permission_callback' => $play, 'callback' => 'cdr_rest_state'));
	register_rest_route(CDR_NS, '/ficha', array('methods' => 'POST', 'permission_callback' => $play, 'callback' => 'cdr_rest_ficha_save'));
	register_rest_route(CDR_NS, '/ficha/(?P<id>\d+)', array(
		array('methods' => 'POST', 'permission_callback' => $play, 'callback' => 'cdr_rest_ficha_save', 'args' => $id_arg),
		array('methods' => 'DELETE', 'permission_callback' => $play, 'callback' => 'cdr_rest_ficha_delete', 'args' => $id_arg),
	));
	register_rest_route(CDR_NS, '/nota', array('methods' => 'POST', 'permission_callback' => $play, 'callback' => 'cdr_rest_nota_save'));
	register_rest_route(CDR_NS, '/nota/(?P<id>\d+)', array(
		array('methods' => 'POST', 'permission_callback' => $play, 'callback' => 'cdr_rest_nota_save', 'args' => $id_arg),
		array('methods' => 'DELETE', 'permission_callback' => $play, 'callback' => 'cdr_rest_nota_delete', 'args' => $id_arg),
	));
	register_rest_route(CDR_NS, '/item', array('methods' => 'POST', 'permission_callback' => $dm, 'callback' => 'cdr_rest_item_save'));
	register_rest_route(CDR_NS, '/item/(?P<id>\d+)', array(
		array('methods' => 'POST', 'permission_callback' => $dm, 'callback' => 'cdr_rest_item_save', 'args' => $id_arg),
		array('methods' => 'DELETE', 'permission_callback' => $dm, 'callback' => 'cdr_rest_item_delete', 'args' => $id_arg),
	));
	register_rest_route(CDR_NS, '/compendio', array('methods' => 'POST', 'permission_callback' => $dm, 'callback' => function ($r) {
		$parts = $r->get_param('parts');
		if (is_array($parts)) {
			/* Guardado por secciones: solo llegan las partes que cambiaron y se mezclan con lo guardado. */
			$cur = json_decode((string) get_option('cdr_compendio', ''), true);
			if (!is_array($cur)) { $cur = array(); }
			foreach ($parts as $k => $v) { $k = (string) $k; if ($v === null) { unset($cur[$k]); } else { $cur[$k] = $v; } }
			$d = cdr_json_in($cur);
		} else {
			$d = cdr_json_in($r->get_param('data'));
		}
		if (is_wp_error($d)) { return $d; }
		update_option('cdr_compendio', wp_json_encode($d), false);
		$v = (int) get_option('cdr_compendio_v', 0) + 1;
		update_option('cdr_compendio_v', $v, false);
		return array('ok' => true, 'v' => $v);
	}));
	register_rest_route(CDR_NS, '/campana', array('methods' => 'POST', 'permission_callback' => $dm, 'callback' => function ($r) {
		$n = sanitize_text_field((string) $r->get_param('nombre'));
		if ($n === '') { return new WP_Error('cdr_nombre', 'Ponle un nombre a la campaña.', array('status' => 400)); }
		$all = cdr_campanas();
		$id = 'c' . strtolower(wp_generate_password(8, false, false));
		$all[$id] = array('nombre' => $n, 'token' => wp_generate_password(20, false, false), 'creada' => time());
		update_option('cdr_campanas', $all, false);
		return array('id' => $id);
	}));
	register_rest_route(CDR_NS, '/campana/(?P<cid>c[A-Za-z0-9]+)', array(
		array('methods' => 'POST', 'permission_callback' => $dm, 'callback' => function ($r) {
			$all = cdr_campanas(); $id = (string) $r['cid'];
			if (!isset($all[$id])) { return new WP_Error('cdr_no', 'No existe esa campaña.', array('status' => 404)); }
			$n = sanitize_text_field((string) $r->get_param('nombre'));
			if ($n !== '') { $all[$id]['nombre'] = $n; }
			if ($r->get_param('regenerar')) { $all[$id]['token'] = wp_generate_password(20, false, false); }
			update_option('cdr_campanas', $all, false);
			return array('ok' => true, 'link' => cdr_camp_link($id));
		}),
		array('methods' => 'DELETE', 'permission_callback' => $dm, 'callback' => function ($r) {
			$all = cdr_campanas(); $id = (string) $r['cid'];
			if (!isset($all[$id])) { return array('ok' => true); }
			if (count($all) < 2) { return new WP_Error('cdr_no', 'Tiene que quedar al menos una campaña.', array('status' => 400)); }
			foreach (get_posts(array('post_type' => 'cdr_ficha', 'post_status' => 'private', 'posts_per_page' => -1, 'no_found_rows' => true)) as $p) {
				if (cdr_ficha_camp($p) === $id) { return new WP_Error('cdr_no', 'La campaña todavía tiene fichas. Bórralas o muévelas a otra campaña primero.', array('status' => 400)); }
			}
			unset($all[$id]);
			update_option('cdr_campanas', $all, false);
			$k = cdr_combates(); unset($k[$id]); update_option('cdr_combates', wp_json_encode($k), false);
			return array('ok' => true);
		}),
	));
	register_rest_route(CDR_NS, '/jugador/(?P<id>\d+)', array(
		array('methods' => 'POST', 'permission_callback' => $dm, 'args' => $id_arg, 'callback' => function ($r) {
			$u = get_userdata((int) $r['id']);
			if (!$u || cdr_role($u->ID) !== 'jugador') { return new WP_Error('cdr_no', 'Solo se pueden asignar campañas a jugadores.', array('status' => 400)); }
			$all = cdr_campanas();
			$c = array_values(array_filter(array_map('strval', (array) $r->get_param('camps')), function ($x) use ($all) { return isset($all[$x]); }));
			if (!$c) { return new WP_Error('cdr_no', 'El jugador debe estar en al menos una campaña.', array('status' => 400)); }
			update_user_meta($u->ID, 'cdr_camps', $c);
			return array('ok' => true, 'camps' => $c);
		}),
		array('methods' => 'DELETE', 'permission_callback' => $dm, 'args' => $id_arg, 'callback' => function ($r) {
			$u = get_userdata((int) $r['id']);
			if (!$u || cdr_role($u->ID) !== 'jugador') { return new WP_Error('cdr_no', 'Solo se puede eliminar a jugadores.', array('status' => 400)); }
			$did = (string) get_user_meta($u->ID, 'cdr_discord_id', true);
			if ($did && $r->get_param('bloquear')) { $b = cdr_bloqueados(); $b[$did] = array('nombre' => $u->display_name, 'fecha' => time()); update_option('cdr_bloqueados', $b, false); }
			foreach (get_posts(array('post_type' => 'cdr_nota', 'post_status' => 'any', 'author' => $u->ID, 'posts_per_page' => -1, 'fields' => 'ids', 'no_found_rows' => true)) as $nid) { wp_delete_post($nid, true); }
			$fichas = get_posts(array('post_type' => 'cdr_ficha', 'post_status' => 'any', 'author' => $u->ID, 'posts_per_page' => -1, 'no_found_rows' => true));
			if ($r->get_param('borrar_fichas')) { foreach ($fichas as $p) { wp_delete_post($p->ID, true); } }
			else { foreach ($fichas as $p) { wp_update_post(array('ID' => $p->ID, 'post_author' => get_current_user_id())); update_post_meta($p->ID, 'cdr_ex_jugador', $u->display_name); } }
			require_once ABSPATH . 'wp-admin/includes/user.php';
			wp_delete_user($u->ID, get_current_user_id());
			return array('ok' => true);
		}),
	));
	register_rest_route(CDR_NS, '/bloqueado/(?P<did>\d+)', array('methods' => 'DELETE', 'permission_callback' => $dm, 'callback' => function ($r) {
		$b = cdr_bloqueados(); unset($b[(string) $r['did']]); update_option('cdr_bloqueados', $b, false);
		return array('ok' => true);
	}));
	register_rest_route(CDR_NS, '/discord/login', array('methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'cdr_discord_login'));
	register_rest_route(CDR_NS, '/discord/callback', array('methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => 'cdr_discord_callback'));
});

function cdr_ficha_out($p) {
	$o = get_userdata($p->post_author);
	$ex = (string) get_post_meta($p->ID, 'cdr_ex_jugador', true);
	return array('id' => (string) $p->ID, 'owner' => (int) $p->post_author, 'ownerName' => $o ? $o->display_name : '', 'exJugador' => $ex, 'data' => cdr_post_json($p), 'upd' => strtotime($p->post_modified_gmt) * 1000);
}
function cdr_item_visible($p, $uid) {
	$para = get_post_meta($p->ID, 'cdr_para', true);
	if ($para === 'todos') { $c = (string) get_post_meta($p->ID, 'cdr_campana', true); return $c === '' || in_array($c, cdr_user_camps($uid), true); }
	if ($para === 'algunos') { return in_array((int) $uid, array_map('intval', (array) get_post_meta($p->ID, 'cdr_jugadores', true)), true); }
	return false;
}
function cdr_rest_state() {
	$uid = get_current_user_id();
	$dm = cdr_is_dm();
	$q = array('post_type' => 'cdr_ficha', 'post_status' => 'private', 'posts_per_page' => -1, 'orderby' => 'title', 'order' => 'ASC', 'no_found_rows' => true);
	if (!$dm) { $q['author'] = $uid; }
	$fichas = array_map('cdr_ficha_out', get_posts($q));
	$notas = array_map(function ($p) { return array('id' => (string) $p->ID, 'data' => cdr_post_json($p)); },
		get_posts(array('post_type' => 'cdr_nota', 'post_status' => 'private', 'posts_per_page' => -1, 'author' => $uid, 'no_found_rows' => true)));
	$items = array();
	foreach (get_posts(array('post_type' => 'cdr_item', 'post_status' => 'private', 'posts_per_page' => -1, 'no_found_rows' => true)) as $p) {
		if ($dm || cdr_item_visible($p, $uid)) {
			$it = array('id' => (string) $p->ID, 'data' => cdr_post_json($p), 'upd' => strtotime($p->post_modified_gmt) * 1000);
			if ($dm) { $it['para'] = (string) get_post_meta($p->ID, 'cdr_para', true); $it['jugadores'] = array_map('intval', (array) get_post_meta($p->ID, 'cdr_jugadores', true)); }
			$items[] = $it;
		}
	}
	$comp = json_decode((string) get_option('cdr_compendio', ''), true);
	$out = array('me' => cdr_user_public(wp_get_current_user()), 'compendio' => is_array($comp) ? $comp : null, 'compendioV' => (int) get_option('cdr_compendio_v', 0),
		'fichas' => $fichas, 'notas' => $notas, 'items' => $items, 'now' => time() * 1000);
	$camps = cdr_campanas();
	$mine = cdr_user_camps($uid);
	$out['campanas'] = array();
	foreach ($camps as $id => $c) {
		if (!in_array((string) $id, $mine, true)) { continue; }
		$row = array('id' => (string) $id, 'nombre' => $c['nombre']);
		if ($dm) { $row['link'] = cdr_camp_link($id); }
		$out['campanas'][] = $row;
	}
	$out['campDefault'] = cdr_camp_default();
	if ($dm) {
		$out['bloqueados'] = array();
		foreach (cdr_bloqueados() as $did => $b) { $out['bloqueados'][] = array('did' => (string) $did, 'nombre' => $b['nombre'], 'fecha' => $b['fecha'] * 1000); }
		$out['jugadores'] = array_values(array_map('cdr_user_public', get_users(array('role__in' => array('cdr_jugador', 'cdr_dm', 'administrator'), 'orderby' => 'display_name'))));
		$out['esAdmin'] = current_user_can('manage_options');
	}
	return $out;
}
function cdr_can_touch($p, $type) {
	if (!$p || $p->post_type !== $type) { return false; }
	if ($type === 'cdr_nota') { return (int) $p->post_author === get_current_user_id(); }
	return cdr_is_dm() || (int) $p->post_author === get_current_user_id();
}
function cdr_rest_ficha_save($r) {
	$id = (int) $r['id'];
	$d = cdr_json_in($r->get_param('data'));
	if (is_wp_error($d)) { return $d; }
	$author = get_current_user_id();
	if ($id) {
		$p = get_post($id);
		if (!cdr_can_touch($p, 'cdr_ficha')) { return new WP_Error('cdr_no', 'No puedes editar esta ficha.', array('status' => 403)); }
		$author = (int) $p->post_author;
	}
	if (!cdr_is_dm()) { $d['tipo'] = 'jugador'; }
	$ok = cdr_user_camps(get_current_user_id());
	$c = isset($d['campana']) ? (string) $d['campana'] : '';
	if (!in_array($c, $ok, true)) { $d['campana'] = $id ? cdr_ficha_camp(get_post($id)) : $ok[0]; if (!cdr_is_dm() && !in_array($d['campana'], $ok, true)) { $d['campana'] = $ok[0]; } }
	$res = cdr_save_post('cdr_ficha', $id, $author, $d['name'] ?? 'Ficha', $d);
	if (is_wp_error($res)) { return $res; }
	return cdr_ficha_out(get_post($res));
}
function cdr_rest_ficha_delete($r) {
	$p = get_post((int) $r['id']);
	if (!cdr_can_touch($p, 'cdr_ficha')) { return new WP_Error('cdr_no', 'No puedes borrar esta ficha.', array('status' => 403)); }
	wp_delete_post($p->ID, true);
	return array('ok' => true);
}
function cdr_rest_nota_save($r) {
	$id = (int) $r['id'];
	$d = cdr_json_in($r->get_param('data'));
	if (is_wp_error($d)) { return $d; }
	if ($id && !cdr_can_touch(get_post($id), 'cdr_nota')) { return new WP_Error('cdr_no', 'No puedes editar esta nota.', array('status' => 403)); }
	$res = cdr_save_post('cdr_nota', $id, get_current_user_id(), $d['titulo'] ?? 'Nota', $d);
	return is_wp_error($res) ? $res : array('id' => (string) $res);
}
function cdr_rest_nota_delete($r) {
	$p = get_post((int) $r['id']);
	if (!cdr_can_touch($p, 'cdr_nota')) { return new WP_Error('cdr_no', 'No puedes borrar esta nota.', array('status' => 403)); }
	wp_delete_post($p->ID, true);
	return array('ok' => true);
}
function cdr_rest_item_save($r) {
	$id = (int) $r['id'];
	if ($id) { $p = get_post($id); if (!$p || $p->post_type !== 'cdr_item') { return new WP_Error('cdr_no', 'No existe.', array('status' => 404)); } }
	$d = cdr_json_in($r->get_param('data'));
	if (is_wp_error($d)) { return $d; }
	$para = in_array($r->get_param('para'), array('dm', 'todos', 'algunos'), true) ? $r->get_param('para') : 'dm';
	$jug = array_values(array_filter(array_map('intval', (array) $r->get_param('jugadores'))));
	$camps = cdr_campanas();
	$cid = isset($d['campana']) && isset($camps[(string) $d['campana']]) ? (string) $d['campana'] : '';
	$res = cdr_save_post('cdr_item', $id, get_current_user_id(), $d['titulo'] ?? 'Elemento', $d, array('cdr_para' => $para, 'cdr_jugadores' => $jug, 'cdr_campana' => $cid));
	return is_wp_error($res) ? $res : array('id' => (string) $res);
}
function cdr_rest_item_delete($r) {
	$p = get_post((int) $r['id']);
	if (!$p || $p->post_type !== 'cdr_item') { return new WP_Error('cdr_no', 'No existe.', array('status' => 404)); }
	wp_delete_post($p->ID, true);
	return array('ok' => true);
}

/* ------------------------------------------------------------------ Discord */
function cdr_go($args = array()) { wp_safe_redirect(add_query_arg($args, home_url('/'))); exit; }
function cdr_discord_login($r) {
	$s = cdr_settings();
	if (!$s['client_id'] || !$s['client_secret']) { cdr_go(array('cdr_error' => 'config')); }
	$state = wp_generate_password(32, false, false);
	$inv = preg_replace('/[^A-Za-z0-9]/', '', (string) $r->get_param('invitacion'));
	$camp = preg_replace('/[^A-Za-z0-9]/', '', (string) $r->get_param('campana'));
	$link = ($r->get_param('vincular') && current_user_can('manage_options')) ? get_current_user_id() : 0;
	set_transient('cdr_oauth_' . $state, array('inv' => $inv, 'camp' => $camp, 'link' => $link), 10 * MINUTE_IN_SECONDS);
	setcookie('cdr_oauth', $state, array('expires' => time() + 600, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax'));
	$url = add_query_arg(array('client_id' => rawurlencode($s['client_id']), 'response_type' => 'code', 'redirect_uri' => rawurlencode(cdr_redirect_uri()), 'scope' => 'identify', 'state' => $state), 'https://discord.com/oauth2/authorize');
	wp_redirect($url);
	exit;
}
function cdr_discord_callback($r) {
	$state = (string) $r->get_param('state');
	$cookie = isset($_COOKIE['cdr_oauth']) ? sanitize_text_field(wp_unslash($_COOKIE['cdr_oauth'])) : '';
	$t = $state ? get_transient('cdr_oauth_' . $state) : false;
	if (!$state || !$cookie || !hash_equals($cookie, $state) || !$t) { cdr_go(array('cdr_error' => 'sesion')); }
	delete_transient('cdr_oauth_' . $state);
	if ($r->get_param('error') || !$r->get_param('code')) { cdr_go(array('cdr_error' => 'cancelado')); }
	$s = cdr_settings();
	$tok = wp_remote_post('https://discord.com/api/oauth2/token', array('timeout' => 15, 'body' => array(
		'client_id' => $s['client_id'], 'client_secret' => $s['client_secret'], 'grant_type' => 'authorization_code',
		'code' => (string) $r->get_param('code'), 'redirect_uri' => cdr_redirect_uri())));
	$tb = is_wp_error($tok) ? null : json_decode(wp_remote_retrieve_body($tok), true);
	if (empty($tb['access_token'])) { cdr_go(array('cdr_error' => 'discord')); }
	$me = wp_remote_get('https://discord.com/api/users/@me', array('timeout' => 15, 'headers' => array('Authorization' => 'Bearer ' . $tb['access_token'])));
	$du = is_wp_error($me) ? null : json_decode(wp_remote_retrieve_body($me), true);
	if (empty($du['id'])) { cdr_go(array('cdr_error' => 'discord')); }
	$did = preg_replace('/\D/', '', (string) $du['id']);
	$name = sanitize_text_field($du['global_name'] ?? '') ?: sanitize_text_field($du['username'] ?? 'Aventurero');
	$avatar = !empty($du['avatar']) ? 'https://cdn.discordapp.com/avatars/' . $did . '/' . preg_replace('/[^A-Za-z0-9_]/', '', $du['avatar']) . '.png?size=128' : '';
	$found = get_users(array('meta_key' => 'cdr_discord_id', 'meta_value' => $did, 'number' => 1));
	$user = $found ? $found[0] : null;
	if (!empty($t['link'])) {
		$admin = get_userdata((int) $t['link']);
		if (!$admin || !user_can($admin, 'manage_options')) { cdr_go(array('cdr_error' => 'sesion')); }
		if ($user && (int) $user->ID !== (int) $admin->ID) {
			wp_safe_redirect(add_query_arg(array('page' => 'cdr', 'cdr_vinculo' => 'ocupado'), admin_url('options-general.php'))); exit;
		}
		update_user_meta($admin->ID, 'cdr_discord_id', $did);
		update_user_meta($admin->ID, 'cdr_avatar', esc_url_raw($avatar));
		wp_update_user(array('ID' => $admin->ID, 'display_name' => $name, 'nickname' => $name));
		setcookie('cdr_oauth', '', array('expires' => time() - 3600, 'path' => '/'));
		wp_safe_redirect(add_query_arg(array('page' => 'cdr', 'cdr_vinculo' => 'ok'), admin_url('options-general.php'))); exit;
	}
	$inv = $t['inv'];
	$all = cdr_invites();
	$invOk = $inv && !empty($all[$inv]) && empty($all[$inv]['used_by']);
	$campId = cdr_camp_por_token((string) ($t['camp'] ?? ''));
	if (!empty($t['camp']) && !$campId) { cdr_go(array('cdr_error' => 'link')); }
	if ($campId && isset(cdr_bloqueados()[$did]) && !($user && cdr_role($user->ID))) { cdr_go(array('cdr_error' => 'bloqueado')); }
	if ($campId && !$invOk) {
		if ($user && cdr_role($user->ID) === 'jugador') { cdr_add_camp($user->ID, $campId); }
		elseif ($user && !cdr_role($user->ID)) { $user->set_role('cdr_jugador'); update_user_meta($user->ID, 'cdr_camps', array($campId)); }
		elseif (!$user) {
			$uid = wp_insert_user(array('user_login' => 'discord_' . $did, 'user_pass' => wp_generate_password(40, true, true), 'display_name' => $name, 'nickname' => $name, 'role' => 'cdr_jugador'));
			if (is_wp_error($uid)) { cdr_go(array('cdr_error' => 'registro')); }
			update_user_meta($uid, 'cdr_discord_id', $did);
			update_user_meta($uid, 'cdr_camps', array($campId));
			$user = get_userdata($uid);
		}
	}
	if ($invOk && $all[$inv]['role'] === 'dm' && !cdr_dm_puesto_libre()) { cdr_go(array('cdr_error' => 'dm_lleno')); }
	if ($user && !cdr_role($user->ID)) {
		if (!$invOk) { cdr_go(array('cdr_error' => 'sin_acceso')); }
		$user->set_role($all[$inv]['role'] === 'dm' ? 'cdr_dm' : 'cdr_jugador');
		$all[$inv]['used_by'] = $user->ID; $all[$inv]['used_at'] = time(); update_option('cdr_invites', $all, false);
	}
	if (!$user) {
		if (!$invOk) { cdr_go(array('cdr_error' => 'invitacion')); }
		$uid = wp_insert_user(array('user_login' => 'discord_' . $did, 'user_pass' => wp_generate_password(40, true, true), 'display_name' => $name, 'nickname' => $name,
			'role' => $all[$inv]['role'] === 'dm' ? 'cdr_dm' : 'cdr_jugador'));
		if (is_wp_error($uid)) { cdr_go(array('cdr_error' => 'registro')); }
		update_user_meta($uid, 'cdr_discord_id', $did);
		$all[$inv]['used_by'] = $uid; $all[$inv]['used_at'] = time(); update_option('cdr_invites', $all, false);
		$user = get_userdata($uid);
	}
	wp_update_user(array('ID' => $user->ID, 'display_name' => $name, 'nickname' => $name));
	update_user_meta($user->ID, 'cdr_avatar', esc_url_raw($avatar));
	wp_set_current_user($user->ID);
	wp_set_auth_cookie($user->ID, true, is_ssl());
	setcookie('cdr_oauth', '', array('expires' => time() - 3600, 'path' => '/'));
	cdr_go();
}

/* ------------------------------------------------------------------ página de la plataforma */
add_action('template_redirect', function () {
	$unirse = cdr_path() === 'unirse';
	if (!$unirse && !is_front_page() && !is_home()) { return; }
	if ($unirse) { status_header(200); global $wp_query; if ($wp_query) { $wp_query->is_404 = false; } }
	if (!headers_sent()) {
		header('X-Frame-Options: SAMEORIGIN');
		header('X-Content-Type-Options: nosniff');
		header('Referrer-Policy: strict-origin-when-cross-origin');
		header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
		header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data: blob: https://cdn.discordapp.com; connect-src 'self'; frame-ancestors 'self'; base-uri 'self'; form-action 'self' https://discord.com; object-src 'none'");
	}
	if (!empty($_GET['cdr_salir'])) {
		$n = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
		if (!is_user_logged_in() || wp_verify_nonce($n, 'cdr_salir')) { wp_logout(); cdr_go(); }
		/* Código vencido (por ejemplo, una pestaña abierta hace días): se pide confirmar con un botón. */
		nocache_headers();
		echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Cerrar sesión</title></head><body style="font-family:Georgia,serif;background:#2a070a;color:#f7ecd6;display:grid;place-items:center;min-height:100vh;margin:0"><div style="text-align:center"><p>¿Cerrar la sesión de ' . esc_html(wp_get_current_user()->display_name) . '?</p><p><a href="' . esc_url(add_query_arg(array('cdr_salir' => '1', '_wpnonce' => wp_create_nonce('cdr_salir')), home_url('/'))) . '" style="display:inline-block;background:#c9a23f;color:#2a070a;padding:10px 20px;border-radius:6px;text-decoration:none;font-weight:bold">Sí, cerrar sesión</a> <a href="' . esc_url(home_url('/')) . '" style="color:#f7ecd6;margin-left:12px">Volver</a></p></div></body></html>';
		exit;
	}
	nocache_headers();
	$role = cdr_role();
	if ($role && $unirse) {
		$ctok = isset($_GET['campana']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_GET['campana'])) : '';
		$cid = cdr_camp_por_token($ctok);
		if ($cid && $role === 'jugador') { cdr_add_camp(get_current_user_id(), $cid); }
		cdr_go();
	}
	$assets = CDR_URL;
	$ver = CDR_VERSION . '.' . (string) @filemtime(CDR_DIR . 'app.js');
	header('Content-Type: text/html; charset=utf-8');
	echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#3d0a0e">';
	echo '<title>Grimorio de la Hermandad — Los Cimientos del Reino</title>';
	echo '<link rel="icon" type="image/png" href="' . esc_url($assets . 'logo-64.png') . '"><link rel="apple-touch-icon" href="' . esc_url($assets . 'logo-180.png') . '">';
	echo '<link rel="preconnect" href="https://fonts.googleapis.com"><link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@500;700&family=Cinzel+Decorative:wght@700&family=EB+Garamond:ital,wght@0,400;0,500;0,600;1,400&display=swap" rel="stylesheet">';
	echo '<link rel="stylesheet" href="' . esc_url($assets . 'app.css?v=' . rawurlencode($ver)) . '">';
	if (!$role) {
		$inv = isset($_GET['invitacion']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_GET['invitacion'])) : '';
		$ctok = isset($_GET['campana']) ? preg_replace('/[^A-Za-z0-9]/', '', (string) wp_unslash($_GET['campana'])) : '';
		$cid = cdr_camp_por_token($ctok);
		$cname = $cid ? cdr_campanas()[$cid]['nombre'] : '';
		$err = isset($_GET['cdr_error']) ? sanitize_key(wp_unslash($_GET['cdr_error'])) : '';
		$msgs = array('link' => 'Ese link de campaña ya no es válido. Pídele a la DM el link actual.', 'bloqueado' => 'Tu cuenta no tiene acceso a esta mesa. Habla con la DM.', 'dm_lleno' => 'La mesa ya tiene sus dos DM. Esta invitación no se puede usar.', 'invitacion' => 'Para entrar por primera vez necesitas un link de invitación de la DM. Si ya tienes uno, ábrelo de nuevo.', 'sin_acceso' => 'Tu cuenta no tiene acceso a la mesa. Pide una invitación nueva a la DM.',
			'sesion' => 'La sesión de ingreso expiró. Vuelve a intentarlo.', 'cancelado' => 'Se canceló el ingreso con Discord.', 'discord' => 'Discord no respondió. Vuelve a intentarlo en un momento.',
			'registro' => 'No se pudo crear tu cuenta. Avísale a la DM.', 'config' => 'El ingreso con Discord aún no está configurado.');
		$q = array(); if ($inv) { $q['invitacion'] = $inv; } if ($cid) { $q['campana'] = $ctok; }
		$login = add_query_arg($q, rest_url(CDR_NS . '/discord/login'));
		$invs = cdr_invites();
		$invOk = $inv && !empty($invs[$inv]) && empty($invs[$inv]['used_by']);
		echo '</head><body class="gate"><main class="gatebox">';
		echo '<img class="seal" src="' . esc_url($assets . 'logo-256.png') . '" alt="Los Cimientos del Reino" width="150" height="150">';
		echo '<h1>Grimorio de la Hermandad</h1><p class="sub">' . ($unirse ? 'Ingreso de jugadores' : 'Los Cimientos del Reino') . '</p>';
		if ($invOk) {
			echo $invs[$inv]['role'] === 'dm'
				? '<p class="inv">Fuiste invitada a la mesa como <b>DM</b>. Entra con tu cuenta de Discord para aceptar.</p>'
				: '<p class="inv">La DM te invitó a unirte a la Hermandad como <b>jugador</b>. Entra con tu cuenta de Discord: desde ahí podrás crear y ver tus fichas.</p>';
		} elseif ($inv) { echo '<p class="err">Esta invitación ya fue usada o no existe. Pide una nueva a la DM.</p>'; }
		elseif ($cid) { echo '<p class="inv">Te invitaron a la campaña <b>' . esc_html($cname) . '</b>. Entra con tu cuenta de Discord para unirte como jugador. Puedes volver a usar este mismo link cuando quieras.</p>'; }
		elseif ($ctok && !$err) { echo '<p class="err">Ese link de campaña ya no es válido. Pídele a la DM el link actual.</p>'; }
		elseif ($unirse && !$err) { echo '<p class="err">Para unirte necesitas el link de la campaña que te envía la DM.</p>'; }
		if ($err && isset($msgs[$err])) { echo '<p class="err">' . esc_html($msgs[$err]) . '</p>'; }
		echo '<a class="discord" href="' . esc_url($login) . '"><svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M20.3 4.4A19.6 19.6 0 0 0 15.4 3l-.6 1.3a18 18 0 0 0-5.6 0L8.6 3a19.6 19.6 0 0 0-4.9 1.4C.6 9 0 13.5.3 18a19.8 19.8 0 0 0 6 3l1.3-2a12.7 12.7 0 0 1-2-1l.5-.4a14 14 0 0 0 11.8 0l.5.4a12.7 12.7 0 0 1-2 1l1.3 2a19.8 19.8 0 0 0 6-3c.4-5.2-.7-9.7-3.4-13.6zM8.5 15.3c-1.2 0-2.1-1-2.1-2.3s.9-2.3 2.1-2.3 2.1 1 2.1 2.3-1 2.3-2.1 2.3zm7 0c-1.2 0-2.1-1-2.1-2.3s.9-2.3 2.1-2.3 2.1 1 2.1 2.3-.9 2.3-2.1 2.3z"/></svg>Entrar con Discord</a>';
		echo '<p class="hint">' . ($unirse || $invOk || $cid ? 'La primera vez que entres quedarás registrado con tu cuenta de Discord. Después entras directo desde la portada.' : 'Solo entran los DM y los jugadores que ya fueron invitados. ¿Eres jugador nuevo? Abre el link de invitación que te mandó la DM.') . '</p></main></body></html>';
		exit;
	}
	$cfg = array('rest' => esc_url_raw(rest_url(CDR_NS . '/')), 'nonce' => wp_create_nonce('wp_rest'), 'salir' => add_query_arg(array('cdr_salir' => '1', '_wpnonce' => wp_create_nonce('cdr_salir')), home_url('/')), 'admin' => current_user_can('manage_options') ? admin_url() : '');
	echo '<script>window.CDR=' . wp_json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP) . ';</script></head><body>';
	$shell = CDR_DIR . 'shell.html';
	echo file_exists($shell) ? str_replace('{{ASSETS}}', esc_url($assets), file_get_contents($shell)) : '<p style="color:#fff;padding:2rem">Faltan los archivos de la plataforma.</p>';
	foreach (array('seed.js', 'app.js') as $f) { echo '<script src="' . esc_url($assets . $f . '?v=' . rawurlencode($ver)) . '"></script>'; }
	echo '</body></html>';
	exit;
});

/* ------------------------------------------------------------------ ajustes en el escritorio */
add_action('admin_menu', function () {
	add_options_page('Cimientos del Reino', 'Cimientos del Reino', 'manage_options', 'cdr', 'cdr_admin_page');
});
function cdr_admin_page() {
	if (!current_user_can('manage_options')) { return; }
	$msg = '';
	if (isset($_POST['cdr_guardar']) && check_admin_referer('cdr_ajustes')) {
		$s = cdr_settings();
		$s['client_id'] = sanitize_text_field(wp_unslash($_POST['client_id'] ?? ''));
		$sec = sanitize_text_field(wp_unslash($_POST['client_secret'] ?? ''));
		if ($sec !== '') { $s['client_secret'] = $sec; }
		update_option('cdr_settings', $s, false);
		$msg = 'Ajustes guardados.';
	}
	$link = '';
	if (isset($_POST['cdr_inv_dm']) && check_admin_referer('cdr_ajustes')) {
		if (cdr_dm_puesto_libre()) { cdr_borrar_inv_dm_pendientes(); $link = cdr_invite_link(cdr_new_invite('dm', 'Invitación de la segunda DM')); }
		else { $msg = 'La mesa ya tiene sus dos DM. Quita a la DM actual si necesitas invitar a otra persona.'; }
	}
	if (isset($_POST['cdr_quitar_dm']) && check_admin_referer('cdr_ajustes')) {
		$q = get_userdata((int) $_POST['cdr_quitar_dm']);
		if ($q && in_array('cdr_dm', (array) $q->roles, true)) { $q->set_role('subscriber'); update_user_meta($q->ID, 'cdr_revocado', time()); $msg = 'Se quitó el acceso de DM.'; }
	}
	if (isset($_GET['cdr_vinculo'])) { $msg = $_GET['cdr_vinculo'] === 'ok' ? 'Tu cuenta de Discord quedó vinculada. Ya puedes entrar a la plataforma con Discord.' : 'Esa cuenta de Discord ya está usada por otro usuario de la mesa.'; }
	$me = wp_get_current_user();
	$mi_did = get_user_meta($me->ID, 'cdr_discord_id', true);
	$vincular = add_query_arg(array('vincular' => 1, '_wpnonce' => wp_create_nonce('wp_rest')), rest_url(CDR_NS . '/discord/login'));
	$pend = array_filter(cdr_invites(), function ($i) { return $i['role'] === 'dm' && empty($i['used_by']); });
	$s = cdr_settings();
	echo '<div class="wrap"><h1>Cimientos del Reino</h1>';
	if ($msg) { echo '<div class="notice notice-success"><p>' . esc_html($msg) . '</p></div>'; }
	echo '<form method="post">'; wp_nonce_field('cdr_ajustes');
	echo '<h2>Ingreso con Discord</h2><p>Dirección de redirección para la app de Discord (OAuth2 → Redirects):<br><code>' . esc_html(cdr_redirect_uri()) . '</code></p>';
	echo '<table class="form-table"><tr><th><label for="cid">Client ID</label></th><td><input id="cid" name="client_id" class="regular-text" value="' . esc_attr($s['client_id']) . '"></td></tr>';
	echo '<tr><th><label for="cs">Client Secret</label></th><td><input id="cs" name="client_secret" type="password" class="regular-text" autocomplete="off" placeholder="' . ($s['client_secret'] ? 'Guardado. Déjalo vacío para conservarlo.' : '') . '"></td></tr></table>';
	submit_button('Guardar', 'primary', 'cdr_guardar');
	echo '<h2>Los DM de la mesa</h2><p>La mesa tiene dos DM: tú, como administrador, y una DM invitada. Los jugadores se invitan desde la plataforma, en la sección Hermandad.</p>';
	echo '<table class="widefat striped" style="max-width:720px"><tbody>';
	echo '<tr><td><b>' . esc_html($me->display_name) . '</b> (tú, administrador)</td><td>' . ($mi_did ? 'Discord vinculado ✓' : 'Discord sin vincular') . '</td><td><a class="button' . ($mi_did ? '' : ' button-primary') . '" href="' . esc_url($vincular) . '">' . ($mi_did ? 'Cambiar cuenta de Discord' : 'Vincular mi Discord') . '</a></td></tr>';
	$dms = cdr_dm_invitados();
	foreach ($dms as $id) { $u = get_userdata($id); echo '<tr><td><b>' . esc_html($u->display_name) . '</b> (DM)</td><td>Entra con Discord ✓</td><td><button class="button" name="cdr_quitar_dm" value="' . (int) $id . '" onclick="return confirm(\'¿Quitar el acceso de DM a esta persona?\')">Quitar DM</button></td></tr>'; }
	if (!$dms) {
		echo '<tr><td colspan="2">' . ($pend ? 'Segunda DM: invitación enviada, aún sin usar.' : 'Segunda DM: sin invitar.') . '</td><td>';
		submit_button($pend ? 'Crear un link nuevo' : 'Crear invitación de DM', 'secondary', 'cdr_inv_dm', false);
		echo '</td></tr>';
	}
	echo '</tbody></table>';
	if ($link) { echo '<p>Link de un solo uso para la DM (el anterior, si había, dejó de servir):</p><p><input class="large-text" readonly value="' . esc_attr($link) . '" onclick="this.select()"></p>'; }
	if (!$mi_did) { echo '<p><em>Vincula tu Discord para entrar a la plataforma con Discord, igual que tu pareja y los jugadores. Antes, guarda el Client ID y el Client Secret.</em></p>'; }
	echo '</form><h2>Mesa</h2><p><a class="button" href="' . esc_url(home_url('/')) . '">Abrir la plataforma</a></p></div>';
}
}
