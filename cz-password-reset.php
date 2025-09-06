<?php
/**
 * Plugin Name: CZ Password Reset
 * Description: Front-end "Forgot Password" + "Reset Password" pages with shortcodes and custom email link.
 * Version: 1.0.0
 * Author: Cigno Zen
 */

if ( ! defined('ABSPATH') ) exit;

/**
 * On activate: create "Password dimenticata" and "Reimposta password" pages if missing.
 */
register_activation_hook(__FILE__, function () {
    // Create "Password dimenticata" page with [cz_forgot_password]
    if ( ! get_page_by_path('password-dimenticata') ) {
        wp_insert_post([
            'post_title'   => 'Password dimenticata',
            'post_name'    => 'password-dimenticata',
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_content' => '[cz_forgot_password]'
        ]);
    }

    // Create "Reimposta password" page with [cz_reset_password]
    if ( ! get_page_by_path('reset-password') ) {
        wp_insert_post([
            'post_title'   => 'Reimposta password',
            'post_name'    => 'reset-password',
            'post_type'    => 'page',
            'post_status'  => 'publish',
            'post_content' => '[cz_reset_password]'
        ]);
    }
});

/**
 * Helpers
 */
function cz_cpr_get_forgot_page_url() : string {
    $p = get_page_by_path('password-dimenticata');
    return $p ? get_permalink($p) : wp_lostpassword_url();
}
function cz_cpr_get_reset_page_url(array $args = []) : string {
    $p = get_page_by_path('reset-password');
    $url = $p ? get_permalink($p) : wp_login_url();
    return !empty($args) ? add_query_arg($args, $url) : $url;
}

/**
 * Filter the "Lost your password?" link to point to our custom page.
 */
add_filter('lostpassword_url', function ($url, $redirect) {
    return cz_cpr_get_forgot_page_url();
}, 10, 2);

/**
 * Replace the reset link in the email with our front-end page.
 * We build a simple, clean email body.
 */
add_filter('retrieve_password_message', function ($message, $key, $user_login, $user_data) {
    $reset_url = cz_cpr_get_reset_page_url([
        'key'   => $key,
        'login' => rawurlencode($user_login),
    ]);

    $site_name = wp_specialchars_decode(get_option('blogname'), ENT_QUOTES);
    $lines = [
        "Qualcuno ha richiesto di reimpostare la password per l'account su {$site_name}.",
        "Se sei stato tu, clicca sul link qui sotto per scegliere una nuova password:",
        $reset_url,
        "",
        "Se non hai fatto tu la richiesta, ignora questa email.",
    ];
    return implode("\n\n", $lines);
}, 10, 4);

/**
 * Shortcode: [cz_forgot_password]
 * Renders the "forgot password" form and handles success/error messages via query args.
 */
add_shortcode('cz_forgot_password', function ($atts) {
    if (is_user_logged_in()) {
        return '<div class="czpr-notice">Sei già autenticato.</div>';
    }

    $sent   = isset($_GET['sent']);
    $error  = isset($_GET['error']) ? sanitize_key($_GET['error']) : '';
    $errors = [
        'nonce'  => 'Sessione scaduta. Riprova.',
        'empty'  => 'Inserisci username o email.',
        'invalid' => 'Utente non trovato oppure email non valida.',
        'blocked' => 'Richiesta non consentita.',
        'unknown' => 'Si è verificato un errore. Riprova.',
    ];

    ob_start(); ?>
    <div class="czpr-wrap czpr-forgot">
      <h2>Password dimenticata</h2>
      <?php if ($sent): ?>
        <div class="czpr-success">Se esiste un account corrispondente, abbiamo inviato una email con il link per reimpostare la password.</div>
      <?php else: ?>
        <?php if ($error && isset($errors[$error])): ?>
          <div class="czpr-error"><?php echo esc_html($errors[$error]); ?></div>
        <?php endif; ?>

        <form class="czpr-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
          <input type="hidden" name="action" value="cz_forgot_password">
          <?php wp_nonce_field('cz_forgot_password'); ?>
          <p class="czpr-field">
            <label for="czpr_user_login">Username o Email</label>
            <input id="czpr_user_login" class="form-control" type="text" name="user_login" required>
          </p>
          <p class="czpr-actions">
            <button class="form-control" type="submit">Invia link di reimpostazione</button>
          </p>
        </form>
      <?php endif; ?>
    </div>
    <?php

    $html = ob_get_clean();
    return apply_filters('czpr_forgot_html', $html);
});

/**
 * Handle POST: forgot password -> send email
 */
add_action('admin_post_nopriv_cz_forgot_password', function () {
    $redirect = cz_cpr_get_forgot_page_url();

    if ( ! isset($_POST['_wpnonce']) || ! wp_verify_nonce($_POST['_wpnonce'], 'cz_forgot_password') ) {
        wp_safe_redirect(add_query_arg('error', 'nonce', $redirect)); exit;
    }

    $login = isset($_POST['user_login']) ? sanitize_text_field(wp_unslash($_POST['user_login'])) : '';
    if ( '' === $login ) {
        wp_safe_redirect(add_query_arg('error', 'empty', $redirect)); exit;
    }

    // Core expects $_POST['user_login']
    $_POST['user_login'] = $login;

    // Use WordPress core routine to trigger email; returns true|WP_Error
    $result = retrieve_password();

    if ( $result === true ) {
        wp_safe_redirect(add_query_arg('sent', '1', $redirect)); exit;
    }

    if ( is_wp_error($result) ) {
        $code = $result->get_error_code();
        // Normalize some common errors → friendly codes
        $map = [
            'invalid_email'     => 'invalid',
            'invalidcombo'      => 'invalid',
            'invalid_username'  => 'invalid',
        ];
        $friendly = isset($map[$code]) ? $map[$code] : 'unknown';
        wp_safe_redirect(add_query_arg('error', $friendly, $redirect)); exit;
    }

    wp_safe_redirect(add_query_arg('error', 'unknown', $redirect)); exit;
});

/**
 * Shortcode: [cz_reset_password]
 * Shows the "set new password" form if key/login are valid, else shows error.
 */
add_shortcode('cz_reset_password', function ($atts) {
    if (isset($_GET['reset']) && $_GET['reset'] === 'done') {
        // Success screen
        $login_url = wp_login_url();
        return '<div class="czpr-wrap czpr-done"><h2>Password aggiornata</h2><p>La tua password è stata reimpostata con successo.</p><p><a class="czpr-button" href="' . esc_url($login_url) . '">Vai al login</a></p></div>';
    }

    $key   = isset($_GET['key'])   ? sanitize_text_field(wp_unslash($_GET['key']))   : '';
    $login = isset($_GET['login']) ? sanitize_text_field(wp_unslash($_GET['login'])) : '';

    if ('' === $key || '' === $login) {
        return '<div class="czpr-wrap"><div class="czpr-error">Link non valido.</div></div>';
    }

    $user = check_password_reset_key($key, $login);

    if ( is_wp_error($user) ) {
        $msg = 'Link non valido o scaduto. Richiedi una nuova email.';
        return '<div class="czpr-wrap"><div class="czpr-error">'. esc_html($msg) .'</div></div>';
    }

    $error = isset($_GET['error']) ? sanitize_key($_GET['error']) : '';
    $errors = [
        'nonce'   => 'Sessione scaduta. Riprova.',
        'match'   => 'Le password non coincidono.',
        'short'   => 'La password è troppo corta.',
        'unknown' => 'Si è verificato un errore. Riprova.',
    ];

    ob_start(); ?>
    <div class="czpr-wrap czpr-reset">
      <h2>Imposta una nuova password</h2>
      <?php if ($error && isset($errors[$error])): ?>
        <div class="czpr-error"><?php echo esc_html($errors[$error]); ?></div>
      <?php endif; ?>

      <form class="czpr-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="cz_do_reset">
        <?php wp_nonce_field('cz_do_reset'); ?>
        <input type="hidden" name="login" value="<?php echo esc_attr($login); ?>">
        <input type="hidden" name="key" value="<?php echo esc_attr($key); ?>">

        <p class="czpr-field">
          <label for="czpr_pass1">Nuova password</label>
          <input id="czpr_pass1" type="password" name="pass1" autocomplete="new-password" required>
        </p>
        <p class="czpr-field">
          <label for="czpr_pass2">Ripeti password</label>
          <input id="czpr_pass2" type="password" name="pass2" autocomplete="new-password" required>
        </p>
        <p class="czpr-actions">
          <button type="submit">Aggiorna password</button>
        </p>
      </form>
    </div>
    <?php
    $html = ob_get_clean();
    return apply_filters('czpr_reset_html', $html);
});

/**
 * Handle POST: perform the actual password reset.
 */
add_action('admin_post_nopriv_cz_do_reset', function () {
    $key   = isset($_POST['key'])   ? sanitize_text_field(wp_unslash($_POST['key']))   : '';
    $login = isset($_POST['login']) ? sanitize_text_field(wp_unslash($_POST['login'])) : '';

    $redirect_base = cz_cpr_get_reset_page_url(['key' => $key, 'login' => rawurlencode($login)]);

    if ( ! isset($_POST['_wpnonce']) || ! wp_verify_nonce($_POST['_wpnonce'], 'cz_do_reset') ) {
        wp_safe_redirect(add_query_arg('error', 'nonce', $redirect_base)); exit;
    }

    $pass1 = isset($_POST['pass1']) ? (string) $_POST['pass1'] : '';
    $pass2 = isset($_POST['pass2']) ? (string) $_POST['pass2'] : '';

    if ($pass1 !== $pass2) {
        wp_safe_redirect(add_query_arg('error', 'match', $redirect_base)); exit;
    }
    if (strlen($pass1) < 8) {
        wp_safe_redirect(add_query_arg('error', 'short', $redirect_base)); exit;
    }

    $user = check_password_reset_key($key, $login);
    if ( is_wp_error($user) ) {
        wp_safe_redirect(add_query_arg('error', 'unknown', $redirect_base)); exit;
    }

    // Perform reset
    reset_password($user, $pass1);

    // Redirect to success screen
    wp_safe_redirect(add_query_arg('reset', 'done', cz_cpr_get_reset_page_url())); exit;
});

add_action('wp_enqueue_scripts', function () {
    if (false === apply_filters('czpr_enqueue_inline_styles', true)) return; // <— guardia
    $css = '/* inline styles here ... */';
    wp_register_style('czpr-inline', false);
    wp_enqueue_style('czpr-inline');
    wp_add_inline_style('czpr-inline', $css);
});
