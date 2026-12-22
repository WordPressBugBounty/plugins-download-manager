<?php

namespace WPDM\Package;

global $gp1c, $tbc;


use WPDM\__\__;
use WPDM\__\Crypt;
use WPDM\__\Session;
use WPDM\__\Template;


class PackageLocks
{

    public function __construct(){

    }

    /**
     * Limit on wrong password guesses before a short lockout, counted per client IP and
     * per lock. Stops an unauthenticated visitor from brute-forcing a package, file or
     * media password through the REST validators and the media password form (CWE-307).
     *
     * @return array{0:int,1:int} [max failures, window in seconds]
     */
    private static function passwordThrottleConfig()
    {
        $max    = (int) apply_filters('wpdm_password_attempt_limit', (int) get_option('__wpdm_password_attempt_limit', 5));
        $window = (int) apply_filters('wpdm_password_attempt_window', (int) get_option('__wpdm_password_attempt_window', 900));
        if ($max < 1)    $max = 5;
        if ($window < 1) $window = 900;

        return array($max, $window);
    }

    /**
     * Transient key for the failed-guess counter. Scoped to the client IP and the lock,
     * so a lockout never spreads to another visitor or another package.
     */
    private static function passwordFailKey($scope, $id)
    {
        return 'wpdm_pwfail_' . md5($scope . '|' . (int) $id . '|' . wpdm_get_client_ip());
    }

    /**
     * Seconds the client must wait before guessing again, or 0 when not locked out.
     */
    public static function passwordLockoutRemaining($scope, $id)
    {
        list($max) = self::passwordThrottleConfig();
        $rec = get_transient(self::passwordFailKey($scope, $id));
        if (is_array($rec) && isset($rec['n'], $rec['exp']) && $rec['n'] >= $max && time() < $rec['exp']) {
            return (int) ($rec['exp'] - time());
        }

        return 0;
    }

    /**
     * Record one wrong guess. The window is fixed from the first failure, so repeated
     * guesses can't keep extending a lockout against a shared IP.
     */
    public static function recordPasswordFailure($scope, $id)
    {
        list(, $window) = self::passwordThrottleConfig();
        $key = self::passwordFailKey($scope, $id);
        $now = time();
        $rec = get_transient($key);
        if (!is_array($rec) || !isset($rec['exp']) || $now >= $rec['exp']) {
            $rec = array('n' => 0, 'exp' => $now + $window);
        }
        $rec['n']++;
        set_transient($key, $rec, max(1, $rec['exp'] - $now));
    }

    /**
     * Clear the counter after a correct password, so a later typo starts fresh.
     */
    public static function clearPasswordFailures($scope, $id)
    {
        delete_transient(self::passwordFailKey($scope, $id));
    }

    /**
     * JSON message shown to a locked-out client.
     */
    public static function passwordLockoutMessage($wait)
    {
        $minutes = max(1, (int) ceil($wait / 60));

        return sprintf(
            /* translators: %d: minutes to wait */
            _n('Too many password attempts. Please try again in %d minute.', 'Too many password attempts. Please try again in %d minutes.', $minutes, 'download-manager'),
            $minutes
        );
    }

    public static function askPassword($package){
        ob_start();
        $unqid = uniqid();
        $field_id = $unqid.'_'.$package['ID'];
        include Template::locate("lock-options/password-lock.php", __DIR__.'/views');
        $data = ob_get_clean();
        return $data;
    }

    public static function reCaptchaLock($package, $buttononly = false){
        ob_start();
        $force = str_replace("=", "", base64_encode("unlocked|" . date("Ymdh")));
        include Template::locate("lock-options/recaptcha-lock.php", __DIR__.'/views');
        return ob_get_clean();
    }

    public static function captchaAction($packageID){
        return 'wpdm_download_' . (int)$packageID;
    }

    function validateCaptcha()
    {
        $limit = get_option('__wpdm_private_link_usage_limit', 3);
        $xpire_period = ((int)get_option('__wpdm_private_link_expiration_period', 3)) * ((int)get_option('__wpdm_private_link_expiration_period_unit', 60));
        $xpire_period = $xpire_period > 0 ? $xpire_period : 3600;
        $packageID = wpdm_query_var('__wpdm_ID', 'int');

        //Only issue a key for a published package that is actually captcha locked and accessible to the current user
        if (!WPDM()->package->canIssueKey($packageID, 'captcha_lock')) {
            wp_send_json(['error' => __("Invalid request!", "download-manager")]);
        }

        // The widget on a package's page is rendered with that package's own action name, so a
        // captcha solved for one package cannot be spent on another
        $action = self::captchaAction($packageID);
        $ret = wpdm_recaptcha_enterprise_verify(wpdm_query_var('reCaptchaVerify'), $action);
        if ($ret['success'] && hash_equals($action, (string)wpdm_valueof($ret, 'action'))) {
            $download_url = WPDM()->package->expirableDownloadLink($packageID, $limit, $xpire_period);
            $data['downloadurl'] = $download_url;
        } else {
            $data['error'] = __("Captcha Verification Failed!", "wpmdpro");
        }

        wp_send_json($data);
        die();
    }

    function validatePassword()
    {
        $password = isset($_REQUEST['password']) ? sanitize_text_field($_REQUEST['password']) : null;
        $packageID = wpdm_query_var('__wpdm_ID', ['validate' => 'int']);
        $passwords = WPDM()->package->isPasswordProtected($packageID);
        $passwordUsage = maybe_unserialize(get_post_meta($packageID, '__wpdm_password_usage', true));
        $passwordUsageLimit = (int)get_post_meta($packageID, 'password_usage_limit', true);

	    if(!$password || !$packageID) wp_send_json(['msg' => __("Invalid request!", "download-manager"), 'success' => false]);

        $limit = (int)get_option('__wpdm_private_link_usage_limit', 3);
		if($limit < 1) $limit = 3;
        $expirePeriod = ((int)get_option('__wpdm_private_link_expiration_period', 60)) * ((int)get_option('__wpdm_private_link_expiration_period_unit', 60));
        $expirePeriod = $expirePeriod > 0 ? $expirePeriod : 3600;

        $data = [ 'success' => false ];
        $error = false;

	    //Check if given password lock is not active, or the package is not published or accessible to the current user
	    if (!$passwords || !WPDM()->package->canIssueKey($packageID, 'password_lock')) {
		    $data['message'] = __("Invalid request!", "download-manager");
		    $file = array();
		    $error = true;
		    wp_send_json($data);
	    }

        //Stop brute-force guessing: block once too many wrong guesses came from this IP for this package
        $wait = self::passwordLockoutRemaining('password', $packageID);
        if ($wait > 0) {
            wp_send_json(['success' => false, 'message' => self::passwordLockoutMessage($wait)], 429);
        }

        //Check if the given password is matched
        //Use strict, timing-safe comparison to avoid PHP type-juggling bypass (e.g. numeric password "123" matched by "1.23e2")
        if ($passwords && !hash_equals((string) $passwords, (string) $password) && substr_count($passwords, "[$password]") < 1) {
            $data['message'] = __("Wrong Password!", "download-manager") . " &nbsp; <span><i class='fas fa-redo'></i> " . __("Try Again", "download-manager") . " </span>";
			$error = true;
        }

        //Check if given password is empty
        if ($passwords && $password == '') {
            $data['message'] = __("Wrong Password!", "download-manager") . " &nbsp; <span class='color-blue'><i class='fas fa-redo'></i> " . __("Try Again", "download-manager") . " </span>";
            $file = array();
            $error = true;
        }

        //A wrong (or empty) guess counts toward the lockout; a correct one clears the counter
        if ($error) {
            self::recordPasswordFailure('password', $packageID);
        } else {
            self::clearPasswordFailures('password', $packageID);
        }

        $passwordUsed = wpdm_valueof($passwordUsage, $password, ['validate' => 'int']);
        if( $passwordUsageLimit > 0  && $passwordUsed >= $passwordUsageLimit)
            $data['message'] = __("Password usages limit exceeded", "download-manager");
        else if(!$error){
            if(!is_array($passwordUsage)) $passwordUsage = [];
            Session::set("pass_verified_" . $packageID, 1);
            $passwordUsage[$password] = wpdm_valueof($passwordUsage, $password, ['validate' => 'int']) + 1;
            update_post_meta($packageID, '__wpdm_password_usage', $passwordUsage);
            $data = ['success' => true, 'downloadurl' => WPDM()->package->expirableDownloadLink($packageID, $limit, $expirePeriod)];
        }
        wp_send_json($data);
    }


}
