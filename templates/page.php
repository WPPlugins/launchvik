<?php
/**
 * Holding page. Variables in scope: $launchvik_settings (settings), $launchvik_mode, $launchvik_launch_ts, $launchvik_bad_link.
 * Override with the `launchvik_template` filter.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$launchvik_show_countdown = ! empty( $launchvik_settings['show_countdown'] ) && $launchvik_launch_ts > time();
?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $launchvik_settings['headline'] . ' – ' . get_bloginfo( 'name' ) ); ?></title>
<?php if ( get_site_icon_url() ) : ?>
<link rel="icon" href="<?php echo esc_url( get_site_icon_url( 32 ) ); ?>">
<?php endif; ?>
<style>
:root{--bg:<?php echo esc_attr( $launchvik_settings['bg_color'] ); ?>;--fg:<?php echo esc_attr( $launchvik_settings['text_color'] ); ?>;--accent:<?php echo esc_attr( $launchvik_settings['accent_color'] ); ?>}
*{box-sizing:border-box}
html,body{margin:0;min-height:100%}
body{min-height:100vh;background:var(--bg);color:var(--fg);font-family:system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;display:flex;align-items:center;justify-content:center;padding:24px 16px;text-align:center;line-height:1.6}
main{max-width:640px;width:100%}
.logo{display:block;max-width:180px;max-height:120px;margin:0 auto 32px}
.bar{width:48px;height:4px;background:var(--accent);border-radius:2px;margin:0 auto 28px}
h1{font-size:clamp(2rem,6vw,3.25rem);line-height:1.15;margin:0 0 16px;letter-spacing:-.02em}
.msg{font-size:1.125rem;opacity:.85}
.msg p{margin:0 0 1em}
.msg a{color:var(--fg)}
.countdown{display:flex;gap:12px;justify-content:center;flex-wrap:wrap;margin-top:32px}
.countdown div{min-width:72px;padding:12px 8px;border:1px solid var(--accent);border-radius:8px}
.countdown b{display:block;font-size:1.75rem;font-variant-numeric:tabular-nums}
.countdown span{font-size:.75rem;text-transform:uppercase;letter-spacing:.08em;opacity:.7}
.notice{display:inline-block;margin-top:32px;padding:10px 14px;font-size:.9rem;border:1px solid var(--accent);border-radius:6px}
.login{position:fixed;right:16px;bottom:16px;font-size:.8rem;color:var(--fg);opacity:.5}
.login:hover{opacity:1}
<?php
// Background image: the photo and a tint of the background color sit in two
// fixed layers behind the content (works on phones, unlike background-attachment: fixed).
// The URL is escaped where it is printed (esc_url() drops quotes, backslashes and "<").
$launchvik_bg_image = $launchvik_settings['bg_image'] ?? '';
if ( $launchvik_bg_image ) :
	?>
body::before,body::after{content:"";position:fixed;inset:0;pointer-events:none}
body::before{background:var(--bg) url("<?php echo esc_url( $launchvik_bg_image ); ?>") center/cover no-repeat}
body::after{background:var(--bg);opacity:<?php echo esc_attr( number_format( (int) $launchvik_settings['bg_overlay'] / 100, 2, '.', '' ) ); ?>}
main{position:relative;z-index:1}
.login{z-index:1}
<?php endif; ?>
</style>
</head>
<body>
<main>
	<?php if ( ! empty( $launchvik_settings['logo_url'] ) ) : ?>
		<img class="logo" src="<?php echo esc_url( $launchvik_settings['logo_url'] ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
	<?php else : ?>
		<div class="bar"></div>
	<?php endif; ?>

	<h1><?php echo esc_html( $launchvik_settings['headline'] ); ?></h1>
	<div class="msg"><?php echo wp_kses_post( wpautop( $launchvik_settings['message'] ) ); ?></div>

	<?php if ( $launchvik_show_countdown ) : ?>
		<div class="countdown" id="launchvik-countdown" aria-live="polite">
			<div data-u="d"><b>0</b><span><?php esc_html_e( 'Days', 'launchvik' ); ?></span></div>
			<div data-u="h"><b>0</b><span><?php esc_html_e( 'Hours', 'launchvik' ); ?></span></div>
			<div data-u="m"><b>0</b><span><?php esc_html_e( 'Minutes', 'launchvik' ); ?></span></div>
			<div data-u="s"><b>0</b><span><?php esc_html_e( 'Seconds', 'launchvik' ); ?></span></div>
		</div>
	<?php endif; ?>

	<?php if ( $launchvik_bad_link ) : ?>
		<p class="notice"><?php esc_html_e( 'This preview link has expired or been turned off. Ask the site owner for a new one.', 'launchvik' ); ?></p>
	<?php endif; ?>
</main>

<?php if ( ! empty( $launchvik_settings['show_login_link'] ) ) : ?>
	<a class="login" href="<?php echo esc_url( wp_login_url() ); ?>"><?php esc_html_e( 'Log in', 'launchvik' ); ?></a>
<?php endif; ?>

<?php if ( $launchvik_show_countdown ) : ?>
<script>
(function(){
	var end = <?php echo (int) $launchvik_launch_ts * 1000; ?>, el = document.getElementById('launchvik-countdown');
	function set(u, v){ el.querySelector('[data-u="' + u + '"] b').textContent = v; }
	function tick(){
		var s = Math.max(0, Math.floor((end - Date.now()) / 1000));
		set('d', Math.floor(s / 86400));
		set('h', Math.floor(s % 86400 / 3600));
		set('m', Math.floor(s % 3600 / 60));
		set('s', s % 60);
		if (s === 0) { clearInterval(t); }
	}
	var t = setInterval(tick, 1000); tick();
})();
</script>
<?php endif; ?>

<?php
// Auto-launch: reload visitors onto the live site a few seconds after launch time.
// Uses the server's clock (seconds remaining), not the visitor's. Browsers cap
// timers at ~24 days, so longer waits are skipped; a later page load handles them.
$launchvik_until_launch = launchvik_scheduled_launch( $launchvik_settings ) - time();
if ( $launchvik_until_launch > 0 && $launchvik_until_launch < 20 * DAY_IN_SECONDS ) :
	?>
<script>setTimeout(function(){ location.reload(); }, <?php echo (int) ( $launchvik_until_launch * 1000 + 5000 ); ?>);</script>
<?php endif; ?>
</body>
</html>
