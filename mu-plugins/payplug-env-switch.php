<?php
/**
 * Plugin Name: PayPlug — bascule environnement (QA / Production)
 * Description: Bascule le SDK PayPlug entre QA et production selon des variables d'environnement. Doit-use : à placer dans wp-content/mu-plugins/ (chargé avant tous les plugins, y compris le module PayPlug). Voir .env.example.
 *
 * POURQUOI CE FICHIER
 * -------------------
 * Le module PayPlug WooCommerce n'a pas de commutateur d'environnement
 * intégré côté build "prod" (leur `src/app.ini` contient bien
 * `environment = qa`, mais aucun code PHP ne le lit — vestige copié de leur
 * module Sylius, qui lui possède un vrai commutateur).
 *
 * Deux façons de tester contre la QA :
 *
 *   A) Utiliser le build QA officiel produit par leur CI (artefact
 *      `payplug-woocommerce-<version>-QA`, job `build-qa-zip` du workflow
 *      GitHub Actions du module). Il a déjà TOUT en QA par défaut — dans ce
 *      cas, laisser PAYPLUG_FORCE_URLS=0 : ce fichier se contente alors de
 *      VÉRIFIER (bandeau admin + log) que l'environnement réel correspond
 *      bien à ce qui est attendu, sans jamais rien écraser.
 *
 *   B) Tester un build PROD du module contre la QA (ex. reproduire un bug
 *      constaté en prod, sans redéployer). Poser PAYPLUG_FORCE_URLS=1 :
 *      ce fichier force alors le SDK sur les URLs QA via les points d'entrée
 *      que le SDK expose explicitement pour ça :
 *
 *        \Payplug\Core\APIRoutes::setApiBaseUrl()      « set from plugin »
 *        \Payplug\Core\APIRoutes::setServiceBaseUrl()  « set from plugin »
 *
 *      Le module lui-même n'est jamais modifié.
 *
 * CONFIGURATION — voir .env.example à la racine du connecteur. WordPress ne
 * lit pas les fichiers .env : charger ces variables dans l'environnement PHP
 * du serveur (Docker `environment:`, `.htaccess` + `SetEnv`, panneau
 * d'hébergement, etc.) — ce fichier les lit ensuite via getenv().
 *
 * SÉCURITÉ : PAYPLUG_ENV vaut 'prod' par défaut si la variable est absente.
 * Un environnement mal configuré échoue donc du côté prod (sûr), jamais du
 * côté QA par accident.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Lit une variable d'environnement avec valeur de repli.
 *
 * @param string $name
 * @param string $default
 *
 * @return string
 */
function payplug_env_switch_get($name, $default = '')
{
    $value = getenv($name);

    return (false === $value || '' === $value) ? $default : $value;
}

/**
 * L'environnement actif : 'qa' ou 'prod'. 'prod' par défaut (sécurité).
 *
 * @return string
 */
function payplug_env_switch_current()
{
    return strtolower(payplug_env_switch_get('PAYPLUG_ENV', 'prod'));
}

/**
 * Faut-il forcer les URLs, ou seulement vérifier ?
 *
 * @return bool
 */
function payplug_env_switch_should_force()
{
    return '1' === payplug_env_switch_get('PAYPLUG_FORCE_URLS', '0');
}

// Constantes de build (IP_API, SECURE_DOMAIN) : à poser AVANT le module,
// donc depuis un mu-plugin. Gardées par un if(!defined()) : un build QA
// officiel les définit déjà lui-même, on ne les écrase pas dans ce cas.
if (payplug_env_switch_should_force() && 'qa' === payplug_env_switch_current()) {
    if (!defined('IP_API')) {
        define('IP_API', payplug_env_switch_get(
            'PAYPLUG_IP_CDN_URL',
            'https://cdn-qa.payplug.com/js/integrated-payment/v1@1/index.js'
        ));
    }
    if (!defined('SECURE_DOMAIN')) {
        define('SECURE_DOMAIN', payplug_env_switch_get('PAYPLUG_SECURE_URL', 'https://secure-qa.payplug.com'));
    }
}

/**
 * Bascule le SDK sur les URLs QA (uniquement si PAYPLUG_FORCE_URLS=1).
 *
 * Hooké sur `plugins_loaded` en priorité très haute (le module charge son
 * autoloader — donc la classe APIRoutes — à ce moment-là), rappelé sur
 * `init` et avant chaque paiement du connecteur par sécurité : le SDK
 * repose sur des propriétés statiques, et certains chemins du module
 * réassignent $API_BASE_URL en cours de route.
 */
function payplug_env_switch_apply()
{
    if ('qa' !== payplug_env_switch_current() || !payplug_env_switch_should_force()) {
        return;
    }
    if (!class_exists('\\Payplug\\Core\\APIRoutes')) {
        return;
    }

    \Payplug\Core\APIRoutes::setApiBaseUrl(payplug_env_switch_get('PAYPLUG_API_URL', 'https://api-qa.payplug.com'));
    \Payplug\Core\APIRoutes::setServiceBaseUrl(payplug_env_switch_get('PAYPLUG_SERVICE_URL', 'https://retail.service-qa.payplug.com'));
}

add_action('plugins_loaded', 'payplug_env_switch_apply', 1);
add_action('init', 'payplug_env_switch_apply', 1);
add_filter('payplug_gateway_payment_data', function ($data) {
    payplug_env_switch_apply();

    return $data;
}, 1, 1);

/**
 * Bandeau admin : l'environnement réel ne peut jamais passer inaperçu.
 * Rouge si la config attendue est 'qa' mais que l'API réelle n'est pas en
 * '-qa.' (build prod non forcé, ou forçage qui n'a pas pris).
 */
add_action('admin_notices', function () {
    if (!class_exists('\\Payplug\\Core\\APIRoutes')) {
        return;
    }

    $expected = payplug_env_switch_current();
    $api      = (string) \Payplug\Core\APIRoutes::$API_BASE_URL;
    $is_qa    = (false !== strpos($api, '-qa.'));

    if ('qa' !== $expected && !$is_qa) {
        return; // prod attendu, prod constaté : rien à signaler.
    }

    $mismatch = ('qa' === $expected) !== $is_qa;

    printf(
        '<div class="notice notice-%s"><p><strong>PayPlug %s</strong> — API : <code>%s</code>%s</p></div>',
        $mismatch ? 'error' : 'warning',
        $is_qa ? 'QA' : 'PRODUCTION',
        esc_html($api),
        $mismatch ? ' — <strong>attention : ne correspond pas à PAYPLUG_ENV=' . esc_html($expected) . '.</strong>' : ''
    );
});

/**
 * Trace l'URL réellement utilisée à chaque paiement — la seule preuve
 * fiable de l'environnement effectivement tapé.
 */
add_action('payplug_gateway_payment_created', function ($order_id, $payment) {
    if (!class_exists('\\Payplug\\Core\\APIRoutes')
        || !class_exists('\\Payplug\\PayplugWoocommerce\\Gateway\\PayplugGateway')) {
        return;
    }
    \Payplug\PayplugWoocommerce\Gateway\PayplugGateway::log(sprintf(
        'PayPlug env switch: PAYPLUG_ENV=%s API_BASE_URL=%s (commande #%s)',
        payplug_env_switch_current(),
        \Payplug\Core\APIRoutes::$API_BASE_URL,
        $order_id
    ));
}, 10, 2);
