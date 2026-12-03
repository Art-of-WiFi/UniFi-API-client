<?php

namespace UniFi_API;

use UniFi_API\Exceptions\ConsoleOfflineException;
use UniFi_API\Exceptions\ControllerErrorException;
use UniFi_API\Exceptions\CurlGeneralErrorException;
use UniFi_API\Exceptions\CurlExtensionNotLoadedException;
use UniFi_API\Exceptions\CurlTimeoutException;
use UniFi_API\Exceptions\EmailInvalidException;
use UniFi_API\Exceptions\InvalidArgumentException;
use UniFi_API\Exceptions\InvalidBaseUrlException;
use UniFi_API\Exceptions\InvalidCurlMethodException;
use UniFi_API\Exceptions\InvalidSiteNameException;
use UniFi_API\Exceptions\JsonDecodeException;
use UniFi_API\Exceptions\LoginFailedException;
use UniFi_API\Exceptions\LoginRequiredException;
use UniFi_API\Exceptions\MacAddressEmptyException;
use UniFi_API\Exceptions\MacAddressInvalidException;
use UniFi_API\Exceptions\MethodDeprecatedException;
use UniFi_API\Exceptions\NotAUnifiOsConsoleException;
use UniFi_API\Exceptions\UnifiApiException;

/**
 * The UniFi API client class.
 *
 * This UniFi API client class is based on the work done by the following developers:
 *    domwo: https://community.ui.com/questions/little-php-class-for-unifi-api/933d3fb3-b401-4499-993a-f9af079a4a3a
 *    fbagnol: https://github.com/fbagnol/class.unifi.php
 * and the API as published by Ubiquiti:
 *    https://dl.ui.com/unifi/<UniFi controller version number>/unifi_sh_api
 *
 * @package UniFi_Controller_API_Client_Class
 * @author  Art of WiFi <info@artofwifi.net>
 * @license This class is subject to the MIT license bundled with this package in the file LICENSE.md
 * @example This directory in the package repository contains a collection of examples:
 *          https://github.com/Art-of-WiFi/UniFi-API-client/tree/master/examples
 */
class Client
{
    /** Constants. */
    const CLASS_VERSION        = '2.4.2';
    const CURL_METHODS_ALLOWED = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH'];
    const DEFAULT_CURL_METHOD  = 'GET';

    /** Periods accepted by stat_series() (Network Application 11.x statistics engine). */
    const STAT_SERIES_PERIODS = ['HOUR', 'DAY', 'WEEK', 'MONTH'];

    /** Site Manager proxy base URL. */
    protected const SITE_MANAGER_BASE_URL = 'https://api.ui.com';

    /**
     * Protected properties.
     *
     * @note do **not** directly edit the property values below, instead use the constructor or the respective
     *       getter and setter functions/methods
     */
    protected string $baseurl                    = '';
    protected string $user                       = '';
    protected string $password                   = '';
    protected string $site                       = '';
    protected string $version                    = '';
    protected bool   $debug                      = false;
    protected bool   $is_logged_in               = false;
    protected bool   $is_unifi_os                = false;
    protected int    $exec_retries               = 0;
    protected string $api_key                    = '';
    protected bool   $is_site_manager_proxy      = false;
    protected string $site_manager_console_id    = '';
    protected string $site_manager_api_key       = '';
    protected string $cookies                    = '';
    protected int    $cookies_created_at         = 0;
    protected        $last_results_raw           = null;
    protected string $last_error_message         = '';
    protected bool   $curl_ssl_verify_peer       = false;
    protected int    $curl_ssl_verify_host       = 0;
    protected int    $curl_http_version          = CURL_HTTP_VERSION_NONE;
    protected string $curl_method                = self::DEFAULT_CURL_METHOD;
    protected int    $curl_request_timeout       = 30;
    protected int    $curl_connect_timeout       = 10;
    protected string $unificookie_name           = 'unificookie';
    protected array  $curl_headers               = [
        'Accept: application/json',
        'Content-Type: application/json',
        'Expect:',
    ];
    protected array  $default_site_stats_attribs = [
        'bytes',
        'wan-tx_bytes',
        'wan-rx_bytes',
        'wlan_bytes',
        'num_sta',
        'lan-num_sta',
        'wlan-num_sta',
        'time',
    ];

    /**
     * Construct an instance of the UniFi API client class.
     *
     * @param string $user username to use when connecting to the UniFi controller
     * @param string $password password to use when connecting to the UniFi controller
     * @param string $baseurl base URL of the UniFi controller which *must* include a 'https://' prefix,
     *                        a port suffix (e.g. :8443) is required for non-UniFi OS controllers,
     *                        do not add trailing slashes, defaults to 'https://127.0.0.1:8443'
     * @param string|null $site short site name to access, defaults to 'default'
     * @param string|null $version the version number of the controller, defaults to '8.0.28'
     * @param bool $ssl_verify whether to validate the controller's SSL certificate or not, a value of true
     *                         is recommended for production environments to prevent potential MitM attacks, defaults
     *                         to false which disables validation of the controller's SSL certificate
     * @param string $unificookie_name name of the cookie to use, defaults to 'unificookie'. This is only necessary
     *                                 when you have multiple apps using this API client on the same web server.
     * @throws CurlExtensionNotLoadedException|InvalidBaseUrlException|InvalidSiteNameException
     */
    public function __construct(
        string  $user,
        string  $password,
        string  $baseurl = 'https://127.0.0.1:8443',
        ?string $site = 'default',
        ?string $version = '8.0.28',
        bool    $ssl_verify = false,
        string  $unificookie_name = 'unificookie'
    )
    {
        if (!extension_loaded('curl')) {
            throw new CurlExtensionNotLoadedException();
        }

        /** A null site or version means the default value. */
        $site    = $site ?? 'default';
        $version = $version ?? '8.0.28';

        $this->check_base_url($baseurl);
        $this->check_site($site);

        $this->baseurl          = trim($baseurl);
        $this->site             = strtolower(trim($site));
        $this->user             = trim($user);
        $this->password         = trim($password);
        $this->version          = trim($version);
        $this->unificookie_name = trim($unificookie_name);

        if ($ssl_verify === true) {
            $this->curl_ssl_verify_peer = true;
            $this->curl_ssl_verify_host = 2;
        }
    }

    /**
     * This method is called as soon as there are no other references to the class instance.
     *
     * @see https://www.php.net/manual/en/language.oop5.decon.php
     * @note to force the class instance to log out when you're done, call logout()
     * @throws CurlGeneralErrorException|CurlTimeoutException
     */
    public function __destruct()
    {
        /** If $_SESSION[$this->unificookie_name] is set, do not log out here. */
        if (isset($_SESSION[$this->unificookie_name])) {
            return;
        }

        /** Log out, if needed. */
        if ($this->is_logged_in) {
            $this->logout();
        }
    }

    /**
     * Login to the UniFi controller.
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Status#client_error_responses
     * @return bool returns true upon a successful login
     * @throws LoginFailedException|CurlTimeoutException|CurlGeneralErrorException
     */
    public function login(): bool
    {
        /** Site Manager proxy mode is stateless, no login needed. */
        if ($this->is_site_manager_proxy) {
            return true;
        }

        /** Skip the login process if already logged in. */
        if ($this->update_unificookie()) {
            $this->is_logged_in = true;
        }

        if ($this->is_logged_in === true) {
            return true;
        }

        /** Prepare cURL and options to check whether this is a "regular" controller or one based on UniFi OS. */
        $ch = $this->get_curl_handle();

        $curl_options = [
            CURLOPT_URL => $this->baseurl . '/',
        ];

        curl_setopt_array($ch, $curl_options);

        /** Execute the cURL request and get the HTTP response code. */
        curl_exec($ch);

        $http_code    = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error_number = curl_errno($ch);

        if ($error_number) {
            if (in_array($error_number, [CURLE_OPERATION_TIMEDOUT, CURLE_OPERATION_TIMEOUTED])) {
                throw new CurlTimeoutException(curl_error($ch), $http_code, curl_getinfo($ch));
            }

            throw new CurlGeneralErrorException(curl_error($ch), $http_code, curl_getinfo($ch));
        }

        /** Keep the response code of the controller type check, to report it if the login fails. */
        $probe_http_code = $http_code;

        /** Prepare the actual login. */
        $curl_options = [
            CURLOPT_POST       => true,
            CURLOPT_POSTFIELDS => json_encode(['username' => $this->user, 'password' => $this->password]),
            CURLOPT_HTTPHEADER => $this->curl_headers,
            CURLOPT_REFERER    => $this->baseurl . '/login',
            CURLOPT_URL        => $this->baseurl . '/api/login',
        ];

        /** Specific to UniFi OS-based controllers. */
        if ($http_code === 200) {
            $this->is_unifi_os         = true;
            $curl_options[CURLOPT_URL] = $this->baseurl . '/api/auth/login';
        }

        curl_setopt_array($ch, $curl_options);

        /** Execute the cURL request and get the HTTP response code. */
        $response  = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        if ($this->debug) {
            print PHP_EOL . '<pre>';
            print PHP_EOL . '-----------LOGIN-------------' . PHP_EOL;
            print_r(curl_getinfo($ch));
            print PHP_EOL . '----------RESPONSE-----------' . PHP_EOL;
            print $response;
            print PHP_EOL . '-----------------------------' . PHP_EOL;
            print '</pre>' . PHP_EOL;
        }

        $error_number = curl_errno($ch);

        if ($error_number) {
            if (in_array($error_number, [CURLE_OPERATION_TIMEDOUT, CURLE_OPERATION_TIMEOUTED])) {
                throw new CurlTimeoutException(curl_error($ch), $http_code, curl_getinfo($ch));
            }

            throw new CurlGeneralErrorException(curl_error($ch), $http_code, curl_getinfo($ch));
        }

        /** If the HTTP response code is 200, we are logged in. */
        if ($http_code === 200) {
            if(PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }

            return $this->is_logged_in = true;
        }

        /**
         * Say which login endpoint was used and why, so that a 404 (no login endpoint at this URL) can be told apart
         * from rejected credentials. The message keeps its "HTTP response: <code>" prefix for consuming code.
         */
        $login_path = $probe_http_code === 200 ? '/api/auth/login' : '/api/login';
        $detected   = $probe_http_code === 200 ? 'a UniFi OS console' : 'a classic controller';

        throw new LoginFailedException(
            'HTTP response: ' . $http_code . ' (POST ' . $login_path . '; GET / returned ' . $probe_http_code
            . ', so treated as ' . $detected . ')',
            $http_code
        );
    }

    /**
     * Logout from the UniFi controller.
     *
     * @return bool true upon success
     * @throws CurlGeneralErrorException|CurlTimeoutException
     */
    public function logout(): bool
    {
        /** Site Manager proxy mode is stateless, no logout needed. */
        if ($this->is_site_manager_proxy) {
            return true;
        }

        /** API key auth is stateless, no logout needed. */
        if ($this->is_api_key_mode()) {
            return true;
        }

        /** Prepare cURL and options. */
        $ch = $this->get_curl_handle();

        $curl_options = [
            CURLOPT_HEADER => true,
            CURLOPT_POST   => true,
        ];

        $logout_path = '/logout';

        if ($this->is_unifi_os) {
            $logout_path                         = '/api/auth/logout';
            $curl_options[CURLOPT_CUSTOMREQUEST] = 'POST';

            $this->create_x_csrf_token_header();
        }

        $curl_options[CURLOPT_HTTPHEADER] = $this->curl_headers;
        $curl_options[CURLOPT_URL]        = $this->baseurl . $logout_path;

        curl_setopt_array($ch, $curl_options);

        /** Execute the cURL request to logout. */
        curl_exec($ch);

        $error_number = curl_errno($ch);

        if ($error_number) {
            if (in_array($error_number, [CURLE_OPERATION_TIMEDOUT, CURLE_OPERATION_TIMEOUTED])) {
                throw new CurlTimeoutException(curl_error($ch), curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_getinfo($ch));
            }

            throw new CurlGeneralErrorException(curl_error($ch), curl_getinfo($ch, CURLINFO_RESPONSE_CODE), curl_getinfo($ch));
        }

        if(PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }

        $this->is_logged_in       = false;
        $this->cookies            = '';
        $this->cookies_created_at = 0;

        return true;
    }

    /****************************************************************
     * Functions to access UniFi controller API routes from here:
     ****************************************************************/

    /**
     * Authorize a client device.
     *
     * @param string $mac client MAC address
     * @param int $minutes minutes (from now) until authorization expires
     * @param int|null $up optional, upload speed limit in kbps
     * @param int|null $down optional, download speed limit in kbps
     * @param int|null $megabytes optional, data transfer limit in MB
     * @param string|null $ap_mac optional, AP MAC address to which the client is connected
     *                            (should result in faster authorization for the client device)
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function authorize_guest(string $mac, int $minutes, ?int $up = null, ?int $down = null, ?int $megabytes = null, ?string $ap_mac = null): bool
    {
        $this->validateMacAddresses($mac);

        $payload = ['cmd' => 'authorize-guest', 'mac' => strtolower($mac), 'minutes' => $minutes];

        /** Append received values for up/down/megabytes/ap_mac to the payload array to be submitted */
        if (!empty($up)) {
            $payload['up'] = $up;
        }

        if (!empty($down)) {
            $payload['down'] = $down;
        }

        if (!empty($megabytes)) {
            $payload['bytes'] = $megabytes;
        }

        if (!empty($ap_mac) && filter_var($ap_mac, FILTER_VALIDATE_MAC)) {
            $payload['ap_mac'] = strtolower($ap_mac);
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stamgr', $payload);
    }

    /**
     * Unauthorize a client device.
     *
     * @param string $mac client MAC address
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function unauthorize_guest(string $mac): bool
    {
        $this->validateMacAddresses($mac);

        $payload = ['cmd' => 'unauthorize-guest', 'mac' => strtolower($mac)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stamgr', $payload);
    }

    /**
     * Reconnect a client device
     *
     * @param string $mac client MAC address
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function reconnect_sta(string $mac): bool
    {
        $this->validateMacAddresses($mac);

        $payload = ['cmd' => 'kick-sta', 'mac' => strtolower($mac)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stamgr', $payload);
    }

    /**
     * Block a client device.
     *
     * @param string $mac client MAC address
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function block_sta(string $mac): bool
    {
        $this->validateMacAddresses($mac);

        $payload = ['cmd' => 'block-sta', 'mac' => strtolower($mac)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stamgr', $payload);
    }

    /**
     * Unblock a client device.
     *
     * @param string $mac client MAC address
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function unblock_sta(string $mac): bool
    {
        $this->validateMacAddresses($mac);

        $payload = ['cmd' => 'unblock-sta', 'mac' => strtolower($mac)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stamgr', $payload);
    }

    /**
     * Forget one or more client devices.
     *
     * @note can be slow (up to 5 minutes) on larger controllers
     * @param array|string $mac array of client MAC addresses (strings) or a single MAC address string
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function forget_sta($mac): bool
    {
        $macs = (array)$mac;

        $this->validateMacAddresses($macs);

        $payload = [
            'cmd'  => 'forget-sta',
            'macs' => array_map('strtolower', $macs)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stamgr', $payload);
    }

    /**
     * Create a new user/client-device.
     *
     * @param string $mac client MAC address
     * @param string $user_group_id _id value for the user group the new user/client-device should belong to which
     *                              can be obtained from the output of list_usergroups()
     * @param string|null $name optional, name to be given to the new user/client-device
     * @param string|null $note optional, note to be applied to the new user/client-device
     * @param bool|null $is_guest optional, defines whether the new user/client-device is a guest or not
     * @param bool|null $is_wired optional, defines whether the new user/client-device is wired or not
     * @return array|bool returns an array with a single object containing details of the new user/client-device on
     *                    success, else returns false
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function create_user(
        string  $mac,
        string  $user_group_id,
        ?string $name = null,
        ?string $note = null,
        ?bool   $is_guest = null,
        ?bool   $is_wired = null
    )
    {
        $this->validateMacAddresses($mac);

        $new_user = ['mac' => strtolower($mac), 'usergroup_id' => $user_group_id];

        if (!empty($name)) {
            $new_user['name'] = $name;
        }

        if (!empty($note)) {
            $new_user['note'] = $note;
        }

        if (!empty($is_guest)) {
            $new_user['is_guest'] = $is_guest;
        }

        if (!empty($is_wired)) {
            $new_user['is_wired'] = $is_wired;
        }

        $payload = ['objects' => [['data' => $new_user]]];

        return $this->fetch_results('/api/s/' . $this->site . '/group/user', $payload);
    }

    /**
     * Add/modify/remove a client-device note
     *
     * @param string $user_id id of the client-device to be modified
     * @param string $note optional, note to be applied to the client-device
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function set_sta_note(string $user_id, string $note = ''): bool
    {
        $payload = ['note' => $note];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/upd/user/' . trim($user_id), $payload);
    }

    /**
     * Add/modify/remove a client device name
     *
     * @param string $user_id id of the client-device to be modified
     * @param string $name optional, name to be applied to the client device, when empty or not set,
     *                        the existing name for the client device is removed
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function set_sta_name(string $user_id, string $name = ''): bool
    {
        $payload = ['name' => $name];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/upd/user/' . trim($user_id), $payload);
    }

    /**
     * Fetch 5-minute site stats.
     *
     * @note - defaults to the past 12 hours
     *       - make sure that the retention policy for 5 minutes stats is set to the correct value in
     *         the controller settings
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs optional, array of attributes to collect. Default values:
     *                            'bytes', 'wan-tx_bytes', 'wan-rx_bytes', 'wlan_bytes', 'num_sta', 'lan-num_sta',
     *                            'wlan-num_sta', 'time'
     *                            Example values:
     *                            'airtime_avg', 'latency_avg', 'latency_min', 'latency_max'
     * @return array|bool returns an array of 5-minute stats objects for the current site
     * @throws UnifiApiException
     */
    public function stat_5minutes_site(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (12 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? $this->default_site_stats_attribs : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/5minutes.site', $payload);
    }

    /**
     * Fetch hourly site stats.
     *
     * @todo add support for optional attrib parameter: airtime_avg
     * @note - defaults to the past 7*24 hours
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs optional, array of attributes to collect.
     * @return array|bool returns an array of hourly stats objects for the current site
     * @throws UnifiApiException
     * @see stat_5minutes_site() for details on attribs
     */
    public function stat_hourly_site(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? $this->default_site_stats_attribs : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/hourly.site', $payload);
    }

    /**
     * Fetch daily site stats.
     *
     * @note - defaults to the past 52*7*24 hours
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs optional, array of attributes to collect.
     * @return array|bool returns an array of daily stats objects for the current site
     * @throws UnifiApiException
     * @see stat_5minutes_site() for details on attribs
     */
    public function stat_daily_site(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? (time() - (time() % 3600)) * 1000 : $end;
        $start   = empty($start) ? $end - (52 * 7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? $this->default_site_stats_attribs : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/daily.site', $payload);
    }

    /**
     * Fetch monthly site stats.
     *
     * @note - defaults to the past 52 weeks (52*7*24 hours)
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs optional, array of attributes to collect.
     * @return array|bool returns an array of monthly stats objects for the current site
     * @throws UnifiApiException
     * @see stat_5minutes_site() for details on attribs
     */
    public function stat_monthly_site(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? (time() - (time() % 3600)) * 1000 : $end;
        $start   = empty($start) ? $end - (52 * 7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? $this->default_site_stats_attribs : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/monthly.site', $payload);
    }

    /**
     * Fetch 5-minutes stats for a single access point or all access points.
     *
     * @note - defaults to the past 12 hours
     *       - make sure that the retention policy for 5 minutes stats is set to the correct value in
     *         the controller settings
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param string|array|null $mac optional, a single AP MAC address to return stats for, or an array of AP
     *                      MAC addresses. When empty, stats for all APs are returned, but note that the
     *                      controller caps such a response at 10 APs; pass an array of MAC addresses to
     *                      work around this limit
     * @param array|null $attribs optional, array of attributes to collect, default: ['bytes', 'num_sta', 'time'].
     *                            Valid values:
     *                            bytes, num_sta, time, wifi_tx_attempts, tx_retries, wifi_tx_dropped,
     *                            mac_filter_rejections, user-wlan-num_sta_connected, user-wlan-num_sta_disconnected,
     *                            na-wifi_tx_attempts, ng-wifi_tx_attempts, na-wifi_tx_dropped, ng-wifi_tx_dropped,
     *                            na-tx_retries, ng-tx_retries, na-tx_packets, ng-tx_packets, na-tx_bytes,
     *                            ng-tx_bytes, na-rx_packets, ng-rx_packets, na-rx_bytes, ng-rx_bytes, rx_bytes, tx_bytes,
     *                            rx_packets, tx_packets, na-num_sta, ng-num_sta, duration, satisfaction
     * @return array|bool returns an array of 5-minute stats objects
     * @throws UnifiApiException
     */
    public function stat_5minutes_aps(?int $start = null, ?int $end = null, $mac = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (12 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['bytes', 'num_sta', 'time'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            if (is_array($mac)) {
                $payload['macs'] = array_values(array_map('strtolower', $mac));
            } else {
                $payload['mac'] = strtolower($mac);
            }
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/5minutes.ap', $payload);
    }

    /**
     * Fetch hourly stats for a single access point or all access points.
     *
     * @note - defaults to the past 7*24 hours
     *       - make sure that the retention policy for hourly stats is set to the correct value in
     *         the controller settings
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param string|array|null $mac optional, a single AP MAC address to return stats for, or an array of AP
     *                         MAC addresses. When empty, stats for all APs are returned, but note that the
     *                         controller caps such a response at 10 APs; pass an array of MAC addresses to
     *                         work around this limit
     * @param array|null $attribs optional, array of attributes to collect, default: (bytes, num_sta, time).
     * @return array|bool returns an array of hourly stats objects
     * @throws UnifiApiException
     * @see stat_5minutes_aps() for supported attribs
     */
    public function stat_hourly_aps(?int $start = null, ?int $end = null, $mac = null, ?array $attribs = null)
    {
        $end     = empty($end) ? (time() * 1000) : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['bytes', 'num_sta', 'time'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            if (is_array($mac)) {
                $payload['macs'] = array_values(array_map('strtolower', $mac));
            } else {
                $payload['mac'] = strtolower($mac);
            }
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/hourly.ap', $payload);
    }

    /**
     * Fetch daily stats for a single access point or all access points.
     *
     * @note - defaults to the past 7*24 hours
     *       - make sure that the retention policy for hourly stats is set to the correct value in
     *         the controller settings
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param string|array|null $mac optional, a single AP MAC address to return stats for, or an array of AP
     *                         MAC addresses. When empty, stats for all APs are returned, but note that the
     *                         controller caps such a response at 10 APs; pass an array of MAC addresses to
     *                         work around this limit
     * @param array|null $attribs optional, array of attributes to collect, default: (bytes, num_sta, time).
     * @return array|bool returns an array of daily stats objects
     * @throws UnifiApiException
     * @see stat_5minutes_aps() for supported attribs
     */
    public function stat_daily_aps(?int $start = null, ?int $end = null, $mac = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['bytes', 'num_sta', 'time'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            if (is_array($mac)) {
                $payload['macs'] = array_values(array_map('strtolower', $mac));
            } else {
                $payload['mac'] = strtolower($mac);
            }
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/daily.ap', $payload);
    }

    /**
     * Fetch monthly stats for a single access point or all access points
     *
     * @note - defaults to the past 52 weeks (52*7*24 hours)
     *       - make sure that the retention policy for hourly stats is set to the correct value in
     *         the controller settings
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param string|array|null $mac optional, a single AP MAC address to return stats for, or an array of AP
     *                         MAC addresses. When empty, stats for all APs are returned, but note that the
     *                         controller caps such a response at 10 APs; pass an array of MAC addresses to
     *                         work around this limit
     * @param array|null $attribs optional, array of attributes to collect, default: (bytes, num_sta, time).
     * @return array|bool returns an array of monthly stats objects
     * @throws UnifiApiException
     * @see stat_5minutes_aps() for supported attribs
     */
    public function stat_monthly_aps(?int $start = null, ?int $end = null, $mac = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (52 * 7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['bytes', 'num_sta', 'time'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            if (is_array($mac)) {
                $payload['macs'] = array_values(array_map('strtolower', $mac));
            } else {
                $payload['mac'] = strtolower($mac);
            }
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/monthly.ap', $payload);
    }

    /**
     * Fetch 5-minutes stats for a single user/client device or all user/client devices.
     *
     * @note - defaults to the past 12 hours
     *       - make sure that the retention policy for 5-minute stats is set to the correct value in
     *         the controller settings
     *       - make sure that the "Clients Historical Data" option has been enabled in the UniFi controller settings in
     *         the Maintenance section
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param string|null $mac optional, MAC address of the user/client device to return stats for
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned, valid values are:
     *                            rx_bytes, tx_bytes, signal, rx_rate, tx_rate, rx_retries, tx_retries, rx_packets,
     *                            tx_packets, satisfaction, wifi_tx_attempts, 'duration'
     *                            default value is ['rx_bytes', 'tx_bytes', 'time']
     * @return array|bool returns an array of 5-minute stats objects
     * @throws UnifiApiException
     */
    public function stat_5minutes_user(?string $mac = null, ?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (12 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'rx_bytes', 'tx_bytes'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            $payload['mac'] = strtolower($mac);
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/5minutes.user', $payload);
    }

    /**
     * Fetch hourly stats for a single user/client device or all user/client devices.
     *
     * @note - defaults to the past 7*24 hours
     *       - make sure that the retention policy for hourly stats is set to the correct value in
     *         the controller settings
     *       - make sure that "Clients Historical Data" has been enabled in the UniFi controller settings in the Maintenance
     *         section
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param string|null $mac optional, MAC address of the user/client device to return stats for
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned
     * @return array|bool returns an array of hourly stats objects
     * @throws UnifiApiException
     * @see stat_5minutes_user() for details on attribs
     */
    public function stat_hourly_user(?string $mac = null, ?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'rx_bytes', 'tx_bytes'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            $payload['mac'] = strtolower($mac);
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/hourly.user', $payload);
    }

    /**
     * Fetch daily stats for a single user/client device or all user/client devices.
     *
     * @note - defaults to the past 7*24 hours
     *       - make sure that the retention policy for daily stats is set to the correct value in
     *         the controller settings
     *       - make sure that "Clients Historical Data" has been enabled in the UniFi controller settings in the Maintenance
     *         section
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param string|null $mac optional, MAC address of the user/client device to return stats for
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned
     * @return array|bool returns an array of daily stats objects
     * @throws UnifiApiException
     * @see stat_5minutes_user() for details on attribs
     */
    public function stat_daily_user(?string $mac = null, ?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'rx_bytes', 'tx_bytes'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            $payload['mac'] = strtolower($mac);
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/daily.user', $payload);
    }

    /**
     * Fetch monthly stats for a single user/client device or all user/client devices.
     *
     * @note - defaults to the past 13 weeks (52*7*24 hours)
     *       - make sure that the retention policy for monthly stats is set to the correct value in
     *         the controller settings
     *       - make sure that "Clients Historical Data" has been enabled in the UniFi controller settings in the Maintenance
     *         section
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param string|null $mac optional, MAC address of the user/client device to return stats for
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned
     * @return array|bool returns an array of monthly stats objects
     * @throws UnifiApiException
     * @see stat_5minutes_user() for details on attribs
     */
    public function stat_monthly_user(?string $mac = null, ?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (13 * 7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'rx_bytes', 'tx_bytes'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            $payload['mac'] = strtolower($mac);
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/monthly.user', $payload);
    }

    /**
     * Fetch 5-minute gateway stats.
     *
     * @note - defaults to the past 12 hours
     *       - make sure that the retention policy for 5 minutes stats is set to the correct value in
     *         the controller settings
     *       - requires a UniFi gateway
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned, valid values are:
     *                            mem, cpu, loadavg_5, lan-rx_errors, lan-tx_errors, lan-rx_bytes,
     *                            lan-tx_bytes, lan-rx_packets, lan-tx_packets, lan-rx_dropped, lan-tx_dropped
     *                            default is ['time', 'mem', 'cpu', 'loadavg_5']
     * @return array|bool returns an array of 5-minute stats objects for the gateway belonging to the current site
     * @throws UnifiApiException
     */
    public function stat_5minutes_gateway(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (12 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'mem', 'cpu', 'loadavg_5'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/5minutes.gw', $payload);
    }

    /**
     * Fetch hourly gateway stats.
     *
     * @note - defaults to the past 7*24 hours
     *       - requires a UniFi gateway
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned
     * @return array|bool returns an array of hourly stats objects for the gateway belonging to the current site
     * @throws UnifiApiException
     * @see stat_5minutes_gateway() for details on attribs
     */
    public function stat_hourly_gateway(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'mem', 'cpu', 'loadavg_5'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/hourly.gw', $payload);
    }

    /**
     * Fetch daily gateway stats.
     *
     * @note - defaults to the past 52 weeks (52*7*24 hours)
     *       - requires a UniFi gateway
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned
     * @return array|bool returns an array of hourly stats objects for the gateway belonging to the current site
     * @throws UnifiApiException
     * @see stat_5minutes_gateway() for details on attribs
     */
    public function stat_daily_gateway(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? (time() - (time() % 3600)) * 1000 : $end;
        $start   = empty($start) ? $end - (52 * 7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'mem', 'cpu', 'loadavg_5'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/daily.gw', $payload);
    }

    /**
     * Fetch monthly gateway stats.
     *
     * @note - defaults to the past 52 weeks (52*7*24 hours)
     *       - requires a UniFi gateway
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param array|null $attribs array containing attributes (strings) to be returned
     * @return array|bool returns an array of monthly stats objects for the gateway belonging to the current site
     * @throws UnifiApiException
     * @see stat_5minutes_gateway() for details on attribs
     */
    public function stat_monthly_gateway(?int $start = null, ?int $end = null, ?array $attribs = null)
    {
        $end     = empty($end) ? (time() - (time() % 3600)) * 1000 : $end;
        $start   = empty($start) ? $end - (52 * 7 * 24 * 3600 * 1000) : $start;
        $attribs = empty($attribs) ? ['time', 'mem', 'cpu', 'loadavg_5'] : array_merge(['time'], $attribs);
        $payload = ['attrs' => $attribs, 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/monthly.gw', $payload);
    }

    /**
     * Fetch speed test results.
     *
     * @note - defaults to the past 24 hours
     *       - requires a UniFi gateway
     *       - Network Application 11.x no longer populates this endpoint, it always returns an empty array there.
     *         Use stat_series() instead and see get_stats_source() to detect which one to call
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @return array|bool returns an array of speed test result objects
     * @throws UnifiApiException
     */
    public function stat_speedtest_results(?int $start = null, ?int $end = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (24 * 3600 * 1000) : $start;
        $payload = ['attrs' => ['xput_download', 'xput_upload', 'latency', 'time'], 'start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/report/archive.speedtest', $payload);
    }

    /**
     * Fetch the statistics source of the controller.
     *
     * @note - Network Application 11.0 moved all time-series statistics to a new statistics engine. This endpoint
     *         reports which one the controller uses: 'LEGACY' (10.x, the stat/report/* endpoints are populated)
     *         or 'MODERN' (11.x and later, the stat/report/* endpoints always return empty results and
     *         stat_series() must be used instead)
     *       - controllers older than 10.x do not have this endpoint and answer with an HTML 404 page, which
     *         surfaces as a JsonDecodeException; treat that as 'LEGACY'
     * @return string|bool 'LEGACY' or 'MODERN'
     * @throws UnifiApiException
     */
    public function get_stats_source()
    {
        return $this->fetch_results('/v2/api/stats/source');
    }

    /**
     * Fetch the statistics schemas supported by stat_series().
     *
     * @note - requires Network Application 11.0 or later, older versions answer with an HTML 404 page which
     *         surfaces as a JsonDecodeException
     *       - each schema object contains the schema 'name', its 'keys' (e.g. siteId, deviceMac, clientId), its
     *         'values' (the value fields a bucket can contain) and its 'nested' groups (each with their own
     *         'name', 'keys' and 'values'), e.g. byRadioBand, byVap, byWlan
     * @return array|bool returns an array of schema objects
     * @throws UnifiApiException
     */
    public function list_stat_schemas()
    {
        return $this->fetch_results('/v2/api/stats/schemas');
    }

    /**
     * Fetch a statistics time series from the Network Application 11.x statistics engine.
     *
     * @note - requires Network Application 11.0 or later (see get_stats_source()), older versions answer with an
     *         HTML 404 page which surfaces as a JsonDecodeException
     *       - the data store starts at the moment the controller was upgraded to 11.x, older history is not
     *         available
     *       - exactly one of $period and $start must be provided. With $period the window is the period ending at
     *         $end and the bucket size follows the period: 'HOUR' and 'DAY' use 5-minute buckets, 'WEEK' hourly
     *         buckets and 'MONTH' 8-hour buckets. With $start (Network Application 11.0.89 and later) the window
     *         is $start to $end and the controller picks the bucket size from the span: up to 1 day 5-minute
     *         buckets, up to 7 days hourly, up to 60 days 8-hour buckets, beyond that calendar months. There is no
     *         daily bucket size; derive daily values from the three 8-hour buckets per day. Network Application
     *         11.0.83 ignores $start, so prefer $period and move $end back to page through history
     *       - $filter uses the same grammar as the official Network API, e.g. "siteId.eq('<site _id>')",
     *         "deviceMac.in('aa:bb:cc:dd:ee:ff','11:22:33:44:55:66')", "clientId.eq('<client mac>')" or
     *         "and(siteId.eq('…'),unitId.isNull())". Without a filter the results contain every key (all sites,
     *         devices or clients). The site key is the site '_id' as returned by stat_sites() or list_sites(), not
     *         the short site name
     *       - $projection selects the fields to return and is a comma-separated list of "values(field,…)" for the
     *         top-level value fields and "nested(group)" or "nested(group(values(field,…)))" for nested groups,
     *         e.g. "values(rxBytes,txBytes),nested(byRadioBand)". Without a projection all top-level values and no
     *         nested groups are returned
     *       - the response is an array of key objects (e.g. with 'siteId' and/or 'deviceMac'), each with a 'series'
     *         array of bucket objects containing 'timestamp' (Unix timestamp in milliseconds), 'duration'
     *         (milliseconds) and the requested values. Values are floats averaged per bucket
     * @param string $schema schema name, see list_stat_schemas(), e.g. 'wanBySite', 'wirelessBySiteByDevice',
     *                       'activityBySiteByClient', 'clientCountBySite', 'systemBySiteByDevice'
     * @param string|null $period optional, one of 'HOUR', 'DAY', 'WEEK' or 'MONTH', defaults to 'DAY' when $start is
     *                            also null
     * @param int|null $end optional, end of the window as a Unix timestamp in milliseconds, defaults to now
     * @param int|null $start optional, start of the window as a Unix timestamp in milliseconds, mutually exclusive
     *                        with $period, requires Network Application 11.0.89 or later
     * @param string|null $filter optional, filter expression
     * @param string|null $projection optional, projection expression
     * @param bool $no_gaps optional, when true the series contains a bucket for every interval in the window, the
     *                      ones without data only carry 'timestamp' and 'duration'; by default such buckets are omitted
     * @return array|bool returns an array of key objects, each containing a 'series' array of bucket objects
     * @throws UnifiApiException|InvalidArgumentException
     */
    public function stat_series(
        string  $schema,
        ?string $period = null,
        ?int    $end = null,
        ?int    $start = null,
        ?string $filter = null,
        ?string $projection = null,
        bool    $no_gaps = false
    ) {
        $schema = trim($schema);

        if ($schema === '') {
            throw new InvalidArgumentException('Schema cannot be empty');
        }

        if ($period !== null && $start !== null) {
            throw new InvalidArgumentException('Provide either a period or a start timestamp, not both');
        }

        if ($period === null && $start === null) {
            $period = 'DAY';
        }

        if ($period !== null) {
            $period = strtoupper(trim($period));

            if (!in_array($period, self::STAT_SERIES_PERIODS, true)) {
                throw new InvalidArgumentException('Invalid period: ' . $period . ', expected one of ' . implode(', ', self::STAT_SERIES_PERIODS));
            }
        }

        $query = ['schema' => $schema];

        if ($period !== null) {
            $query['period'] = $period;
        }

        if ($start !== null) {
            $query['start'] = $start;
        }

        $query['end'] = empty($end) ? time() * 1000 : $end;

        if (!empty($filter)) {
            $query['filter'] = $filter;
        }

        if (!empty($projection)) {
            $query['projection'] = $projection;
        }

        if ($no_gaps) {
            $query['noGaps'] = 'true';
        }

        return $this->fetch_results('/v2/api/stats/recent/series?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
    }

    /**
     * Fetch the aggregated dashboard data.
     *
     * @note - requires Network Application 10.x or later, this is the data source of the dashboard in the
     *         Network Application UI and the replacement for list_dashboard() which Network Application 11.x
     *         removed
     *       - returns a single object with one property per dashboard widget, e.g. 'wan_activity', 'wifi_activity',
     *         'radio_activity', 'wan_history', 'speed_test', 'isp_metrics', 'wifi_connectivity',
     *         'most_active_apps_aps_clients' (top applications, APs and clients by traffic, as a 'usage_by' array
     *         discriminated by 'type') and 'most_common_client_fingerprints' (fingerprint counters, resolve the
     *         ids with list_fingerprint_devices()). The 'dashboard_meta' property lists the widgets present,
     *         which depend on the site (e.g. no gateway widgets without a UniFi gateway)
     *       - history widgets contain 5-minute buckets covering the past $history_seconds seconds
     * @param int $history_seconds optional, length of the history window in seconds, default value is 86400
     *                             (24 hours)
     * @return object|bool returns the aggregated dashboard object
     * @throws UnifiApiException|InvalidArgumentException
     */
    public function list_aggregated_dashboard(int $history_seconds = 86400)
    {
        if ($history_seconds <= 0) {
            throw new InvalidArgumentException('History seconds must be a positive integer');
        }

        return $this->fetch_results('/v2/api/site/' . $this->site . '/aggregated-dashboard?historySeconds=' . $history_seconds);
    }

    /**
     * Fetch IPS/IDS events.
     *
     * @note - defaults to the past 24 hours
     *       - requires a UniFi gateway
     *       - Network Application 11.x removed this endpoint, the controller answers with HTTP 404 (api.err.NotFound)
     *         and this method throws a ControllerErrorException. Use get_system_log('threat-alert') instead
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param int|null $limit optional, maximum number of events to return, defaults to 10000
     * @return array|bool returns an array of IPS/IDS event objects
     * @throws UnifiApiException
     */
    public function stat_ips_events(?int $start = null, ?int $end = null, ?int $limit = null)
    {
        $end     = empty($end) ? time() * 1000 : $end;
        $start   = empty($start) ? $end - (24 * 3600 * 1000) : $start;
        $limit   = empty($limit) ? 10000 : $limit;
        $payload = ['start' => $start, 'end' => $end, '_limit' => $limit];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/ips/event', $payload);
    }

    /**
     * Fetch login sessions
     *
     * @note defaults to the past 7*24 hours
     *
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @param string|null $mac optional, client MAC address to return sessions for (can only be used when start and end
     *                      are also provided)
     * @param string|null $type optional, client type to return sessions for, can be 'all', 'guest' or 'user'; default
     *                      value is 'all'
     * @return array|bool returns an array of login session objects for all devices or a single device
     * @throws UnifiApiException
     */
    public function stat_sessions(?int $start = null, ?int $end = null, ?string $mac = null, ?string $type = 'all')
    {
        if (!in_array($type, ['all', 'guest', 'user'])) {
            return false;
        }

        $end     = empty($end) ? time() : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600) : $start;
        $payload = ['type' => $type, 'start' => $start, 'end' => $end];

        if (!empty($mac)) {
            $payload['mac'] = strtolower($mac);
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/session', $payload);
    }

    /**
     * Fetch latest 'n' login sessions for a single client device
     *
     * @note defaults to the past 7*24 hours
     *
     * @param string $mac client MAC address
     * @param int|null $limit optional, maximum number of sessions to get (default value is 5)
     * @return array|bool returns an array of login session objects for all devices or a single device
     * @throws UnifiApiException
     */
    public function stat_sta_sessions_latest(string $mac, ?int $limit = null)
    {
        $limit   = empty($limit) ? 5 : $limit;
        $payload = ['mac' => strtolower($mac), '_limit' => $limit, '_sort' => '-assoc_time'];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/session', $payload);
    }

    /**
     * Fetch authorizations
     *
     * @note defaults to the past 7*24 hours
     *
     * @param int|null $start optional, Unix timestamp in milliseconds
     * @param int|null $end optional, Unix timestamp in milliseconds
     * @return array|bool returns an array of authorization objects
     * @throws UnifiApiException
     */
    public function stat_auths(?int $start = null, ?int $end = null)
    {
        $end     = empty($end) ? time() : $end;
        $start   = empty($start) ? $end - (7 * 24 * 3600) : $start;
        $payload = ['start' => $start, 'end' => $end];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/authorization', $payload);
    }

    /**
     * Fetch client devices that connected to the site within given timeframe
     *
     * @note $historyhours is only used to select clients that were online within that period,
     *       the returned stats per client are all-time totals, irrespective of the value of $historyhours
     * @param int $historyhours optional, hours to go back (default is 8760 hours or 1 year)
     * @return array|bool returns an array of client device objects
     * @throws UnifiApiException
     */
    public function stat_allusers(int $historyhours = 8760)
    {
        $payload = ['type' => 'all', 'conn' => 'all', 'within' => $historyhours];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/alluser', $payload);
    }

    /**
     * Fetch guest devices
     *
     * @note defaults to the past 7*24 hours
     * @param int $within optional, time frame in hours to go back to list guests with valid access (default = 24*365 hours)
     * @return array|bool returns an array of guest device objects with valid access
     * @throws UnifiApiException
     */
    public function list_guests(int $within = 8760)
    {
        $payload = ['within' => $within];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/guest', $payload);
    }

    /**
     * Fetch online client device(s)
     *
     * @param string|null $mac optional, the MAC address of a single online client device for which the call must be made
     * @return array|bool returns an array of online client device objects, or in case of a single device request, returns a
     *                    single client device object, false upon error
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function list_clients(?string $mac = null)
    {
        if (is_string($mac)) {
            $this->validateMacAddresses($mac);

            $mac = strtolower(trim($mac));
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/sta/' . $mac);
    }

    /**
     * Fetch active client devices
     *
     * @param bool $include_traffic_usage include the traffic usage of the client devices in the response
     * @param bool $include_unifi_devices include UniFi devices in the response
     * @return array|bool returns an array of active client device objects, false upon error
     * @throws UnifiApiException
     */
    public function list_active_clients(bool $include_traffic_usage = true, bool $include_unifi_devices = true)
    {
        $query = http_build_query([
            'include_traffic_usage' => $include_traffic_usage,
            'include_unifi_devices' => $include_unifi_devices,
        ]);

        return $this->fetch_results('/v2/api/site/' . $this->site . '/clients/active?' . $query);
    }

    /**
     * Fetch client devices history (offline client devices)
     *
     * @param bool $only_non_blocked include non-blocked client devices in the response
     * @param bool $include_unifi_devices include UniFi devices in the response
     * @param int $within_hours the number of hours a device has been offline to be included in the response
     *                         (0 = no limit)
     * @return array|bool returns an array of (offline) client device objects, false upon error
     * @throws UnifiApiException
     */
    public function list_clients_history(bool $only_non_blocked = true, bool $include_unifi_devices = true, int $within_hours = 0)
    {
        $query = http_build_query([
            'only_non_blocked'      => $only_non_blocked,
            'include_unifi_devices' => $include_unifi_devices,
            'within_hours'          => $within_hours,
        ]);

        return $this->fetch_results('/v2/api/site/' . $this->site . '/clients/history?' . $query);
    }

    /**
     * Fetch details for a single client device
     *
     * @param string $mac client device MAC address
     * @return array|bool returns an object with the client device information
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function stat_client(string $mac)
    {
        $this->validateMacAddresses($mac);

        return $this->fetch_results('/api/s/' . $this->site . '/stat/user/' . strtolower(trim($mac)));
    }

    /**
     * Fetch fingerprints for client devices
     *
     * @param int $fingerprint_source the id of the client fingerprint_source, starts from 0, this matches the
     *                                fingerprint_source in the client device objects, the default value is 0
     * @return array|bool an array of fingerprints, contain dev_ids, dev_type_ids, family_ids, os_name_ids, os_class_ids
     *                    and vendor_ids, false upon error
     * @throws UnifiApiException
     */
    public function list_fingerprint_devices(int $fingerprint_source = 0)
    {
        return $this->fetch_results('/v2/api/fingerprint_devices/' . $fingerprint_source);
    }

    /**
     * Assign a client device to another group
     *
     * @param string $client_id _id value of the client device to be modified
     * @param string $group_id _id value of the user group to assign client device to
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function set_usergroup(string $client_id, string $group_id): bool
    {
        $payload = ['usergroup_id' => $group_id];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/upd/user/' . trim($client_id), $payload);
    }

    /**
     * Update a client device's fixed IP address (using REST)
     *
     * @param string $client_id _id value for the client device
     * @param bool $use_fixedip determines whether to enable the fixed IP address or not
     * @param string|null $network_id optional, _id value for the network where the ip belongs to
     * @param string|null $fixed_ip optional, IP address, value of client device's fixed_ip field
     * @return array|bool returns an array containing a single object with attributes of the updated client on success
     * @throws UnifiApiException
     */
    public function edit_client_fixedip(string $client_id, bool $use_fixedip, ?string $network_id = null, ?string $fixed_ip = null)
    {
        $this->curl_method = 'PUT';

        $payload = [
            '_id'         => $client_id,
            'use_fixedip' => $use_fixedip,
        ];

        if ($use_fixedip) {
            if ($network_id) {
                $payload['network_id'] = $network_id;
            }

            if ($fixed_ip) {
                $payload['fixed_ip'] = $fixed_ip;
            }
        }

        return $this->fetch_results('/api/s/' . $this->site . '/rest/user/' . trim($client_id), $payload);
    }

    /**
     * Update client device name (using REST)
     *
     * @param string $client_id _id value for the client device
     * @param string $name name of the client
     * @return array|bool returns an array containing a single object with attributes of the updated client on success
     * @throws UnifiApiException
     */
    public function edit_client_name(string $client_id, string $name)
    {
        if (empty($name)) {
            return false;
        }

        $this->curl_method = 'PUT';

        $payload = [
            '_id'  => $client_id,
            'name' => $name,
        ];

        return $this->fetch_results('/api/s/' . $this->site . '/rest/user/' . trim($client_id), $payload);
    }

    /**
     * Fetch user groups
     *
     * @return array|bool returns an array of user group objects
     * @throws UnifiApiException
     */
    public function list_usergroups()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/usergroup');
    }

    /**
     * Create a user group (using REST)
     *
     * @param string $group_name name of the user group
     * @param int $group_dn limit download bandwidth in Kbps (default = -1, which sets bandwidth to unlimited)
     * @param int $group_up limit upload bandwidth in Kbps (default = -1, which sets bandwidth to unlimited)
     * @return array|bool containing a single object with attributes of the new usergroup ("_id", "name",
     *               "qos_rate_max_down", "qos_rate_max_up", "site_id") on success
     * @throws UnifiApiException
     */
    public function create_usergroup(string $group_name, int $group_dn = -1, int $group_up = -1)
    {
        $payload = [
            'name'              => $group_name,
            'qos_rate_max_down' => $group_dn,
            'qos_rate_max_up'   => $group_up,
        ];

        return $this->fetch_results('/api/s/' . $this->site . '/rest/usergroup', $payload);
    }

    /**
     * Modify a user group (using REST)
     *
     * @param string $group_id _id value of the user group
     * @param string $site_id _id value of the site
     * @param string $group_name name of the user group
     * @param int $group_dn limit download bandwidth in Kbps (default = -1, which sets bandwidth to unlimited)
     * @param int $group_up limit upload bandwidth in Kbps (default = -1, which sets bandwidth to unlimited)
     * @return array|bool returns an array containing a single object with attributes of the updated usergroup on success
     * @throws UnifiApiException
     */
    public function edit_usergroup(string $group_id, string $site_id, string $group_name, int $group_dn = -1, int $group_up = -1)
    {
        $this->curl_method = 'PUT';

        $payload = [
            '_id'               => $group_id,
            'name'              => $group_name,
            'qos_rate_max_down' => $group_dn,
            'qos_rate_max_up'   => $group_up,
            'site_id'           => $site_id,
        ];

        return $this->fetch_results('/api/s/' . $this->site . '/rest/usergroup/' . trim($group_id), $payload);
    }

    /**
     * Delete a user group (using REST)
     *
     * @param string $group_id _id value of the user group to delete
     * @return bool returns true on success
     * @throws UnifiApiException
     */
    public function delete_usergroup(string $group_id): bool
    {
        $this->curl_method = 'DELETE';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/usergroup/' . trim($group_id));
    }

    /**
     * Fetch AP groups
     *
     * @return array|bool containing the current AP groups on success
     * @throws UnifiApiException
     */
    public function list_apgroups()
    {
        return $this->fetch_results('/v2/api/site/' . $this->site . '/apgroups');
    }

    /**
     * Create an AP group.
     *
     * @param string $group_name name to assign to the AP group
     * @param array $device_macs optional, array containing the MAC addresses (strings) of the APs to add to the new
     *                            group
     * @return array|bool containing a single object with attributes of the new AP group on success
     * @throws UnifiApiException
     */
    public function create_apgroup(string $group_name, array $device_macs = [])
    {
        $payload = ['device_macs' => $device_macs, 'name' => $group_name];

        return $this->fetch_results('/v2/api/site/' . $this->site . '/apgroups', $payload);
    }

    /**
     * Modify an AP group.
     *
     * @param string $group_id _id value of the AP group to modify
     * @param string $group_name name to assign to the AP group
     * @param array $device_macs array containing the members of the AP group which overwrites the existing
     *                            group_members (passing an empty array clears the AP member list)
     * @return array|bool containing a single object with attributes of the updated AP group on success
     * @throws UnifiApiException
     */
    public function edit_apgroup(string $group_id, string $group_name, array $device_macs)
    {
        $this->curl_method = 'PUT';

        $payload = [
            '_id'            => $group_id,
            'attr_no_delete' => false,
            'name'           => $group_name,
            'device_macs'    => $device_macs,
        ];

        return $this->fetch_results('/v2/api/site/' . $this->site . '/apgroups/' . trim($group_id), $payload);
    }

    /**
     * Delete an AP group.
     *
     * @param string $group_id _id value of the AP group to delete
     * @return bool returns true on success
     * @throws UnifiApiException
     */
    public function delete_apgroup(string $group_id): bool
    {
        $this->curl_method = 'DELETE';

        return $this->fetch_results_boolean('/v2/api/site/' . $this->site . '/apgroups/' . trim($group_id));
    }

    /**
     * Fetch firewall groups (using REST).
     *
     * @param string $group_id optional, _id value of the single firewall group to list
     * @return array|bool containing the current firewall groups or the selected firewall group on success
     * @throws UnifiApiException
     */
    public function list_firewallgroups(string $group_id = '')
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/firewallgroup/' . trim($group_id));
    }

    /**
     * Create a firewall group (using REST).
     *
     * @param string $group_name name to assign to the firewall group
     * @param string $group_type firewall group type; valid values are address-group, ipv6-address-group, port-group
     * @param array $group_members array containing the members of the new group (IPv4 addresses, IPv6 addresses or
     *                              port numbers)
     *                              (default is an empty array)
     * @return array|bool containing a single object with attributes of the new firewall group on success
     * @throws UnifiApiException
     */
    public function create_firewallgroup(string $group_name, string $group_type, array $group_members = [])
    {
        if (!in_array($group_type, ['address-group', 'ipv6-address-group', 'port-group'])) {
            return false;
        }

        $payload = ['name' => $group_name, 'group_type' => $group_type, 'group_members' => $group_members];

        return $this->fetch_results('/api/s/' . $this->site . '/rest/firewallgroup', $payload);
    }

    /**
     * Modify a firewall group (using REST).
     *
     * @param string $group_id _id value of the firewall group to modify
     * @param string $site_id site_id value of the firewall group to modify
     * @param string $group_name name of the firewall group
     * @param string $group_type firewall group type; valid values are address-group, ipv6-address-group,
     *                              port-group,
     *                              group_type cannot be changed for an existing firewall group!
     * @param array $group_members array containing the members of the group (IPv4 addresses, IPv6 addresses or port
     *                              numbers) which overwrites the existing group_members (default is an empty array)
     * @return array|bool containing a single object with attributes of the updated firewall group on success
     * @throws UnifiApiException
     */
    public function edit_firewallgroup(string $group_id, string $site_id, string $group_name, string $group_type, array $group_members = [])
    {
        if (!in_array($group_type, ['address-group', 'ipv6-address-group', 'port-group'])) {
            return false;
        }

        $this->curl_method = 'PUT';

        $payload = [
            '_id'           => $group_id,
            'name'          => $group_name,
            'group_type'    => $group_type,
            'group_members' => $group_members,
            'site_id'       => $site_id,
        ];

        return $this->fetch_results('/api/s/' . $this->site . '/rest/firewallgroup/' . trim($group_id), $payload);
    }

    /**
     * Delete a firewall group (using REST).
     *
     * @param string $group_id _id value of the firewall group to delete
     * @return bool returns true on success
     * @throws UnifiApiException
     */
    public function delete_firewallgroup(string $group_id): bool
    {
        $this->curl_method = 'DELETE';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/firewallgroup/' . trim($group_id));
    }

    /**
     * Fetch firewall rules (using REST).
     *
     * @return array|bool containing the current firewall rules on success
     * @throws UnifiApiException
     */
    public function list_firewallrules()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/firewallrule');
    }

    /**
     * Fetch static routing settings (using REST).
     *
     * @param string $route_id _id value of the static route to get settings for
     * @return array|bool containing the static routes and their settings
     * @throws UnifiApiException
     */
    public function list_routing(string $route_id = '')
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/routing/' . trim($route_id));
    }

    /**
     * Fetch health metrics.
     *
     * @return array|bool  containing health metric objects
     * @throws UnifiApiException
     */
    public function list_health()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/health');
    }

    /**
     * Fetch dashboard metrics.
     *
     * @note Network Application 11.x removed this endpoint, the controller answers with HTTP 404 (api.err.NotFound)
     *       and this method throws a ControllerErrorException. Use list_aggregated_dashboard() instead.
     * @param boolean $five_minutes when true, return stats based on 5 minute intervals,
     *                              returns hourly stats by default
     * @return array|bool containing dashboard metric objects
     * @throws UnifiApiException
     */
    public function list_dashboard(bool $five_minutes = false)
    {
        $path_suffix = $five_minutes ? '?scale=5minutes' : null;

        return $this->fetch_results('/api/s/' . $this->site . '/stat/dashboard' . $path_suffix);
    }

    /**
     * Fetch client devices.
     *
     * @return array|bool containing known client device objects
     * @throws UnifiApiException
     */
    public function list_users()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/user');
    }

    /**
     * List of UniFi devices with a basic subset of properties (e.g., mac, state, adopted, disabled, type, model, name).
     *
     * @return array|bool an array containing known UniFi device objects, false upon error
     * @throws UnifiApiException
     */
    public function list_devices_basic()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/device-basic');
    }

    /**
     * Fetch UniFi devices.
     *
     * @param array|string $macs optional, array containing the MAC addresses (lowercase strings) of the devices
     *                           to filter by. May also be a (lowercase) string containing a single MAC address
     * @return array|bool an array containing known UniFi device objects, optionally filtered by the <macs>
     *                    parameter, false upon error
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function list_devices($macs = [])
    {
        $mac_array = (array)$macs;

        if (!empty($mac_array)) {
            foreach ($mac_array as $mac) {
                $this->validateMacAddresses($mac);
            }
        }

        $payload = ['macs' => array_map('strtolower', $mac_array)];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/device', $payload);
    }

    /**
     * Fetch (device) tags (using REST).
     *
     * @return array|bool containing known device tag objects
     * @throws UnifiApiException
     */
    public function list_tags()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/tag');
    }

    /**
     * Create a (device) tag (using REST).
     *
     * @param string $name required, the tag name to add
     * @param array|null $macs optional, an array of the MAC address(es) for the device(s) to tag with the new tag
     * @return bool return true on success
     * @throws UnifiApiException
     */
    public function create_tag(string $name, ?array $macs = null): bool
    {
        $payload = ['name' => $name];

        if (is_array($macs)) {
            $payload['member_table'] = $macs;
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/tag', $payload);
    }

    /**
     * Set tagged devices (using REST).
     *
     * @param array $macs required, an array of the MAC address(es) for the device(s) to tag
     * @param string $tag_id required, the _id value of the tag to set
     * @return bool return true on success
     * @throws UnifiApiException
     */
    public function set_tagged_devices(array $macs, string $tag_id): bool
    {
        $this->curl_method = 'PUT';

        $payload = ['member_table' => $macs];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/tag/' . $tag_id, $payload);
    }

    /**
     * Get a (device) tag (using REST).
     *
     * @param string $tag_id required, the _id value of the tag to retrieve
     * @return array|bool containing matching tag objects
     * @throws UnifiApiException
     */
    public function get_tag(string $tag_id)
    {
        $this->curl_method = 'GET';

        return $this->fetch_results('/api/s/' . $this->site . '/rest/tag/' . $tag_id);
    }

    /**
     * Delete a (device) tag (using REST).
     *
     * @param string $tag_id required, the _id value of the tag to set
     * @return bool return true on success
     * @throws UnifiApiException
     */
    public function delete_tag(string $tag_id): bool
    {
        $this->curl_method = 'DELETE';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/tag/' . $tag_id);
    }

    /**
     * Fetch rogue/neighboring access points.
     *
     * @param int $within optional, hours to go back to list discovered "rogue" access points (default = 24 hours)
     * @return array|bool containing rogue/neighboring access point objects
     * @throws UnifiApiException
     */
    public function list_rogueaps(int $within = 24)
    {
        $payload = ['within' => $within];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/rogueap', $payload);
    }

    /**
     * Fetch known rogue access points.
     *
     * @return array|bool containing known rogue access point objects
     * @throws UnifiApiException
     */
    public function list_known_rogueaps()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/rogueknown');
    }

    /**
     * Generate a backup.
     *
     * @note this is an experimental function, please do not use unless you know exactly what you're doing
     * @param int $days number of days for which the backup must be generated
     * @return array|bool URL from where the backup file can be downloaded once generated, false upon failure
     * @throws UnifiApiException
     */
    public function generate_backup(int $days = -1)
    {
        $payload = ['cmd' => 'backup', 'days' => $days];

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/backup', $payload);
    }

    /**
     * Download a generated backup file.
     *
     * @note this is an experimental function, please do not use unless you know exactly what you're doing
     * @param string $filepath the path to the generated backup file
     * @return string|bool the raw content of the backup file, false upon failure
     * @throws UnifiApiException|CurlGeneralErrorException|CurlTimeoutException
     */
    public function download_backup(string $filepath)
    {
        return $this->exec_curl($filepath);
    }

    /**
     * Fetch auto backups.
     *
     * @return array|bool containing objects with backup details on success
     * @throws UnifiApiException
     */
    public function list_backups()
    {
        $payload = ['cmd' => 'list-backups'];

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/backup', $payload);
    }

    /**
     * Generate a backup/export of the current site.
     *
     * @note this is an experimental function, please do not use unless you know exactly what you're doing
     * @return array|bool URL from where the backup/export file can be downloaded once generated, false upon failure
     * @throws UnifiApiException
     */
    public function generate_backup_site()
    {
        $payload = ['cmd' => 'export-site'];

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/backup', $payload);
    }

    /**
     * Fetch sites.
     *
     * @return array|bool a list of sites on this controller that the credentials used have access to,
     *                    together with some basic attributes for each site
     * @throws UnifiApiException
     */
    public function list_sites()
    {
        return $this->fetch_results('/api/self/sites');
    }

    /**
     * Fetch sites stats.
     *
     * @return array|bool statistics for all sites hosted on this controller
     * @throws UnifiApiException
     */
    public function stat_sites()
    {
        return $this->fetch_results('/api/stat/sites');
    }

    /**
     * Create a site.
     *
     * @param string $description the long name for the new site
     * @return array|bool false on failure or a single object with attributes of the new site ("_id", "desc", "name") on
     *                    success
     * @throws UnifiApiException
     */
    public function create_site(string $description)
    {
        $payload = ['desc' => $description, 'cmd' => 'add-site'];

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Delete a site.
     *
     * @param string $site_id _id value of the site to delete
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function delete_site(string $site_id): bool
    {
        $payload = ['site' => $site_id, 'cmd' => 'delete-site'];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Change the current site's name.
     *
     * @note immediately after the change, the site is available in the output of the list_sites() function
     * @param string $site_name the new long name for the current site
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_name(string $site_name): bool
    {
        $payload = ['cmd' => 'update-site', 'desc' => $site_name];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Update site country.
     *
     * @param string $country_id _id value of the country key
     * @param object|array $payload a stdClass object or associative array containing the configuration to apply to
     *                              the site. Must be a (partial) object/array structured in the same manner as is
     *                              returned by list_settings() for the section with the "country" key. Valid
     *                              country codes can be obtained using the list_country_codes() function/method.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_country(string $country_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/country/' . trim($country_id),
            $payload
        );
    }

    /**
     * Update site locale.
     *
     * @param string $locale_id _id value of the locale section
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              site. Must be a (partial) object/array structured in the same manner as is
     *                              returned by list_settings() for the section with the "locale" key. Valid
     *                              timezones can be obtained in JavaScript as explained here:
     *                              https://stackoverflow.com/questions/38399465/how-to-get-list-of-all-timezones-in-javascript
     *                              or in PHP using timezone_identifiers_list().
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_locale(string $locale_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/locale/' . trim($locale_id),
            $payload
        );
    }

    /**
     * Update site snmp.
     *
     * @param string $snmp_id _id value of the snmp section
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              site. Must be a (partial) object/array structured in the same manner as is returned
     *                              by list_settings() for the section with the "snmp" key.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_snmp(string $snmp_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/snmp/' . trim($snmp_id),
            $payload
        );
    }

    /**
     * Update site mgmt.
     *
     * @param string $mgmt_id _id value of the mgmt section
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              site. Must be a (partial) object/array structured in the same manner as is returned
     *                              by list_settings() for the section with the "mgmt" key.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_mgmt(string $mgmt_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/mgmt/' . trim($mgmt_id),
            $payload
        );
    }

    /**
     * Update site guest access.
     *
     * @param string $guest_access_id _id value of the guest_access section
     * @param object|array $payload stdClass object or associative array containing the configuration to apply
     *                              to the site. Must be a (partial) object/array structured in the same manner
     *                              as is returned by list_settings() for the section with the "guest_access" key.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_guest_access(string $guest_access_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/guest_access/' . trim($guest_access_id),
            $payload
        );
    }

    /**
     * Update site ntp.
     *
     * @param string $ntp_id _id value of the ntp section
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              site. Must be a (partial) object/array structured in the same manner as is returned
     *                              by list_settings() for the section with the "ntp" key.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_ntp(string $ntp_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/ntp/' . trim($ntp_id),
            $payload
        );
    }

    /**
     * Update site connectivity.
     *
     * @param string $connectivity_id _id value of the connectivity section
     * @param object|array $payload stdClass object or associative array containing the configuration to apply
     *                              to the site. Must be a (partial) object/array structured in the same manner
     *                              as is returned by list_settings() for the section with the "connectivity" key.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_site_connectivity(string $connectivity_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/setting/connectivity/' . trim($connectivity_id),
            $payload
        );
    }

    /**
     * Fetch admins.
     *
     * @return array|bool containing administrator objects for selected site
     * @throws UnifiApiException
     */
    public function list_admins()
    {
        $payload = ['cmd' => 'get-admins'];

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Fetch all admins.
     *
     * @return array|bool containing administrator objects for all sites
     * @throws UnifiApiException
     */
    public function list_all_admins()
    {
        return $this->fetch_results('/api/stat/admin');
    }

    /**
     * Invite a new admin for access to the current site.
     *
     * @note - after issuing a valid request, an invite is sent to the email address provided
     *       - issuing this command against an existing admin triggers a "re-invite"
     * @param string $name name to assign to the new admin user
     * @param string $email email address to assign to the new admin user
     * @param bool $enable_sso optional, whether SSO is allowed for the new admin
     *                         default value is true which enables the SSO capability
     * @param bool $readonly optional, whether the new admin has readonly
     *                       permissions, default value is false which gives the new admin
     *                       Administrator permissions
     * @param bool $device_adopt optional, whether the new admin has permissions to
     *                           adopt devices, default value is false.
     * @param bool $device_restart optional, whether the new admin has permissions to
     *                             restart devices, default value is false.
     * @return bool true on success
     * @throws EmailInvalidException|UnifiApiException
     */
    public function invite_admin(
        string $name,
        string $email,
        bool   $enable_sso = true,
        bool   $readonly = false,
        bool   $device_adopt = false,
        bool   $device_restart = false
    ): bool
    {
        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new EmailInvalidException();
        }

        $payload = [
            'name'        => trim($name),
            'email'       => $email,
            'for_sso'     => $enable_sso,
            'cmd'         => 'invite-admin',
            'role'        => 'admin',
            'permissions' => [],
        ];

        if ($readonly) {
            $payload['role'] = 'readonly';
        }

        if ($device_adopt) {
            $payload['permissions'][] = 'API_DEVICE_ADOPT';
        }

        if ($device_restart) {
            $payload['permissions'][] = 'API_DEVICE_RESTART';
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Assign an existing admin to the current site.
     *
     * @param string $admin_id _id value of the admin user to assign, can be obtained using the
     *                         list_all_admins() method/function
     * @param bool $readonly optional, whether the new admin has readonly
     *                       permissions, default value is false which gives the new admin Administrator permissions
     * @param bool $device_adopt optional, whether the new admin has permissions to
     *                           adopt devices, default value is false.
     * @param bool $device_restart optional, whether the new admin has permissions to
     *                             restart devices, default value is false.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function assign_existing_admin(
        string $admin_id,
        bool   $readonly = false,
        bool   $device_adopt = false,
        bool   $device_restart = false
    ): bool
    {
        $payload = [
            'cmd'         => 'grant-admin',
            'admin'       => trim($admin_id),
            'role'        => 'admin',
            'permissions' => [],
        ];

        if ($readonly) {
            $payload['role'] = 'readonly';
        }

        if ($device_adopt) {
            $payload['permissions'][] = 'API_DEVICE_ADOPT';
        }

        if ($device_restart) {
            $payload['permissions'][] = 'API_DEVICE_RESTART';
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Update an admin of the current site.
     *
     * @param string $admin_id _id value of the admin user to update, can be obtained using the
     *                         list_all_admins() method/function
     * @param string $name update the name of the admin user
     * @param string $email update the email address of the admin user
     * @param string $password optionally update the password of the admin user
     * @param bool $readonly optional, whether the new admin has readonly
     *                       permissions, default value is false which gives the new admin
     *                       Administrator permissions
     * @param bool $device_adopt optional, whether the new admin has permissions to
     *                           adopt devices, default value is false.
     * @param bool $device_restart optional, whether the new admin has permissions to
     *                             restart devices, default value is false.
     * @return bool true on success
     * @throws EmailInvalidException|UnifiApiException
     */
    public function update_admin(
        string $admin_id,
        string $name,
        string $email,
        string $password = '',
        bool   $readonly = false,
        bool   $device_adopt = false,
        bool   $device_restart = false,
        ?bool  $is_super = null
    ): bool
    {
        $email = trim($email);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new EmailInvalidException();
        }

        $payload = [
            'admin'       => trim($admin_id),
            'name'        => trim($name),
            'email'       => $email,
            'cmd'         => 'update-admin',
            'role'        => 'admin',
            'x_password'  => $password,
            'permissions' => [],
        ];

        if ($readonly) {
            $payload['role'] = 'readonly';
        }

        if ($device_adopt) {
            $payload['permissions'][] = 'API_DEVICE_ADOPT';
        }

        if ($device_restart) {
            $payload['permissions'][] = 'API_DEVICE_RESTART';
        }

        if (!is_null($is_super)) {
            $payload['is_super'] = $is_super;
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Revoke an admin from the current site.
     *
     * @note only non-superadmin accounts can be revoked
     * @param string $admin_id _id value of the admin to revoke, can be obtained using the
     *                         list_all_admins() method/function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function revoke_admin(string $admin_id): bool
    {
        $payload = ['cmd' => 'revoke-admin', 'admin' => $admin_id];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Delete an admin entirely.
     *
     * @note Make sure the admin is revoked from all the sites before deleting
     * @param string $admin_id _id value of the admin to delete, can be obtained using the
     *                         list_all_admins() method/function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function delete_admin(string $admin_id): bool
    {
        $payload = ['cmd' => 'revoke-super-admin', 'admin' => $admin_id];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Grant an admin super admin
     *
     * @param string $admin_id _id value of the admin to grant super admin, can be obtained using the
     *                         list_all_admins() method/function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function grant_super_admin(string $admin_id): bool
    {
        $payload = ['cmd' => 'grant-super-admin', 'admin' => $admin_id];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Fetch WLAN groups.
     *
     * @return array|bool containing known wlan_groups
     * @throws UnifiApiException
     */
    public function list_wlan_groups()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/wlangroup');
    }

    /**
     * Fetch sysinfo.
     *
     * @return array containing known sysinfo data
     * @throws UnifiApiException
     */
    public function stat_sysinfo()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/sysinfo');
    }

    /**
     * Fetch controller status.
     *
     * @note login is not required, except for UniFi OS-based controllers
     * @return bool true upon success (controller is online)
     * @throws UnifiApiException
     */
    public function stat_status(): bool
    {
        return $this->fetch_results_boolean('/status', null, $this->is_unifi_os);
    }

    /**
     * Fetch full controller status.
     *
     * @note login is not required, except for UniFi OS-based controllers
     * @return bool|array status array upon success, false upon failure
     * @throws UnifiApiException
     */
    public function stat_full_status()
    {
        $this->fetch_results_boolean('/status', null, $this->is_unifi_os);

        return json_decode($this->get_last_results_raw());
    }

    /**
     * Fetch device name mappings.
     *
     * @note login is not required, except for UniFi OS-based controllers
     * @return bool|array mappings array upon success, false upon failure
     * @throws UnifiApiException
     */
    public function list_device_name_mappings()
    {
        $this->fetch_results_boolean('/dl/firmware/bundles.json', null, $this->is_unifi_os);

        return json_decode($this->get_last_results_raw());
    }

    /**
     * Fetch self.
     *
     * @return array|bool containing information about the logged-in user
     * @throws UnifiApiException
     */
    public function list_self()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/self');
    }

    /**
     * Fetch vouchers.
     *
     * @param int|null $create_time optional, create time of the vouchers to fetch in Unix timestamp in seconds
     * @return array|bool containing hotspot voucher objects
     * @throws UnifiApiException
     */
    public function stat_voucher(?int $create_time = null)
    {
        $payload = isset($create_time) ? ['create_time' => $create_time] : [];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/voucher', $payload);
    }

    /**
     * Fetch payments.
     *
     * @param int|null $within optional, number of hours to go back to fetch payments
     * @return array|bool containing hotspot payments
     * @throws UnifiApiException
     */
    public function stat_payment(?int $within = null)
    {
        $path_suffix = isset($within) ? '?within=' . $within : '';

        return $this->fetch_results('/api/s/' . $this->site . '/stat/payment' . $path_suffix);
    }

    /**
     * Create a hotspot operator (using REST).
     *
     * @param string $name name for the hotspot operator
     * @param string $x_password clear text password for the hotspot operator
     * @param string $note optional, note to attach to the hotspot operator
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function create_hotspotop(string $name, string $x_password, string $note = ''): bool
    {
        $payload = ['name' => $name, 'x_password' => $x_password];
        if (!empty($note)) {
            $payload['note'] = trim($note);
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/hotspotop', $payload);
    }

    /**
     * Fetch hotspot operators (using REST).
     *
     * @return array|bool containing hotspot operators
     * @throws UnifiApiException
     */
    public function list_hotspotop()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/hotspotop');
    }

    /**
     * Create voucher(s).
     *
     * @note please use the stat_voucher() method/function to retrieve the newly created voucher(s) by create_time
     * @param int $minutes minutes the voucher is valid after activation (expiration time)
     * @param int $count number of vouchers to create, default value is 1
     * @param int $quota single-use or multi-use vouchers, value '0' is for multi-use, '1' is for single-use,
     *                   'n' is for multi-use n times
     * @param string $note note text to add to voucher when printing
     * @param int|null $up upload speed limit in kbps
     * @param int|null $down download speed limit in kbps
     * @param int|null $megabytes data transfer limit in MB
     * @return array|bool containing a single object/array which contains the create_time(stamp) of the voucher(s)
     *                    created, false upon failure
     * @throws UnifiApiException
     */
    public function create_voucher(
        int    $minutes,
        int    $count = 1,
        int    $quota = 0,
        string $note = '',
        ?int   $up = null,
        ?int   $down = null,
        ?int   $megabytes = null
    )
    {
        $payload = [
            'cmd'    => 'create-voucher',
            'expire' => $minutes,
            'n'      => $count,
            'quota'  => $quota,
        ];

        if (!empty($note)) {
            $payload['note'] = trim($note);
        }

        if (!is_null($up)) {
            $payload['up'] = $up;
        }

        if (!is_null($down)) {
            $payload['down'] = $down;
        }

        if (!is_null($megabytes)) {
            $payload['bytes'] = $megabytes;
        }

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/hotspot', $payload);
    }

    /**
     * Revoke voucher.
     *
     * @param string $voucher_id _id value of the voucher to revoke
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function revoke_voucher(string $voucher_id): bool
    {
        $payload = ['_id' => $voucher_id, 'cmd' => 'delete-voucher'];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/hotspot', $payload);
    }

    /**
     * Extend guest authorization.
     *
     * @param string $guest_id _id value of the guest to extend the authorization for
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function extend_guest_validity(string $guest_id): bool
    {
        $payload = ['_id' => $guest_id, 'cmd' => 'extend'];
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/hotspot', $payload);
    }

    /**
     * Fetch port forwarding stats.
     *
     * @return array|bool containing port forwarding stats
     * @throws UnifiApiException
     */
    public function list_portforward_stats()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/portforward');
    }

    /**
     * Fetch DPI stats.
     *
     * @return array|bool containing DPI stats
     * @throws UnifiApiException
     */
    public function list_dpi_stats()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/dpi');
    }

    /**
     * Fetch filtered DPI stats.
     *
     * @param string $type optional, whether to returns stats by app or by category, valid values:
     *                           'by_cat' or 'by_app'
     * @param array|null $cat_filter optional, array containing numeric category ids to filter by,
     *                           only to be combined with a "by_app" value for $type
     * @return array|bool containing filtered DPI stats
     * @throws UnifiApiException
     */
    public function list_dpi_stats_filtered(string $type = 'by_cat', ?array $cat_filter = null)
    {
        if (!in_array($type, ['by_cat', 'by_app'])) {
            return false;
        }

        $payload = ['type' => $type];

        if (is_array($cat_filter) && $type === 'by_app') {
            $payload['cats'] = $cat_filter;
        }

        return $this->fetch_results('/api/s/' . $this->site . '/stat/sitedpi', $payload);
    }

    /**
     * Fetch current channels.
     *
     * @return array|bool containing currently allowed channels
     * @throws UnifiApiException
     */
    public function list_current_channels()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/current-channel');
    }

    /**
     * Fetch country codes.
     *
     * @note these codes following the ISO standard:
     * https://en.wikipedia.org/wiki/ISO_3166-1_numeric
     *
     * @return array|bool containing available country codes
     * @throws UnifiApiException
     */
    public function list_country_codes()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/ccode');
    }

    /**
     * Fetch port forwarding settings.
     *
     * @return array|bool containing port forwarding settings
     * @throws UnifiApiException
     */
    public function list_portforwarding()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/portforward');
    }

    /**
     * Fetch port configurations.
     *
     * @return array|bool containing port configurations
     * @throws UnifiApiException
     */
    public function list_portconf()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/portconf');
    }

    /**
     * Fetch VoIP extensions.
     *
     * @return array|bool containing VoIP extensions
     * @throws UnifiApiException
     */
    public function list_extension()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/extension');
    }

    /**
     * Fetch site settings.
     *
     * @return array|bool containing site configuration settings
     * @throws UnifiApiException
     */
    public function list_settings()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/get/setting');
    }

    /**
     * Adopt a device to the current site.
     *
     * @param string|array $macs device MAC address or an array of MAC addresses
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function adopt_device($macs): bool
    {
        $mac_array = (array)$macs;

        $this->validateMacAddresses($mac_array);

        $payload = [
            'macs' => array_map('strtolower', $mac_array),
            'cmd' => 'adopt'
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Adopt a device using custom SSH credentials.
     *
     * @param string $mac device MAC address
     * @param string $ip IP to use for SSH connection
     * @param string $username SSH username
     * @param string $password SSH password
     * @param string $url inform URL to point the device to
     * @param int $port optional, SSH port
     * @param bool $ssh_key_verify optional, if true, verify the SSH key for the device
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function advanced_adopt_device(
        string $mac,
        string $ip,
        string $username,
        string $password,
        string $url,
        int    $port = 22,
        bool   $ssh_key_verify = true
    ): bool
    {
        $this->validateMacAddresses($mac);

        $payload = [
            'cmd'          => 'adv-adopt',
            'mac'          => strtolower($mac),
            'ip'           => $ip,
            'username'     => $username,
            'password'     => $password,
            'url'          => $url,
            'port'         => $port,
            'sshKeyVerify' => $ssh_key_verify,
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Migrate one or more devices.
     *
     * @param string|array $macs single device MAC address string or an array of MAC addresses
     * @param string $inform_url inform URL to point the device to (e.g., http://10.1.0.10:9080/inform)
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function migrate_device($macs, string $inform_url): bool
    {
        $mac_array = (array)$macs;

        $this->validateMacAddresses($mac_array);

        $payload = [
            'cmd'        => 'migrate',
            'inform_url' => $inform_url,
            'macs'       => array_map('strtolower', $mac_array)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Cancel migration for one or more devices.
     *
     * @param string|array $macs single device MAC address string or an array of MAC addresses
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function cancel_migrate_device($macs): bool
    {
        $mac_array = (array)$macs;

        $this->validateMacAddresses($mac_array);

        $payload = [
            'cmd'  => 'cancel-migrate',
            'macs' => array_map('strtolower', $mac_array)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Reboot one or more devices.
     *
     * @param string|array $macs single device MAC address string or an array of MAC addresses
     * @param string $reboot_type optional, two options: 'soft' or 'hard', defaults to soft
     *                            - soft can be used for all devices, requests a plain restart of that device
     *                            - hard is special for PoE switches, also requests a power cycle on all PoE
     *                              capable ports. Keep in mind that a 'hard' reboot
     *                            - does *NOT* trigger a factory-reset.
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function restart_device($macs, string $reboot_type = 'soft'): bool
    {
        $mac_array = (array)$macs;

        $this->validateMacAddresses($mac_array);

        $payload = [
            'cmd'  => 'restart',
            'macs' => array_map('strtolower', $mac_array)
        ];

        if (!empty($reboot_type) && in_array($reboot_type, ['soft', 'hard'])) {
            $payload['reboot_type'] = strtolower($reboot_type);
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Force the provision of one or more devices.
     *
     * @note unclear whether this function is still supported across all controller versions
     * @param string|array $mac single device MAC address string or an array of MAC addresses
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function force_provision($mac): bool
    {
        $mac_array = (array)$mac;

        if (empty($mac_array)) {
            throw new MacAddressEmptyException();
        }

        foreach ($mac_array as $mac) {
            if (empty($mac)) {
                throw new MacAddressEmptyException();
            }

            if (!filter_var($mac, FILTER_VALIDATE_MAC)) {
                throw new MacAddressInvalidException();
            }
        }

        $payload = [
            'cmd'  => 'force-provision',
            'macs' => array_map('strtolower', $mac_array)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr/', $payload);
    }

    /**
     * Reboot a UniFi CloudKey.
     *
     * @note this API call has no effect on UniFi controllers *not* running on a UniFi OS device
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function reboot_cloudkey(): bool
    {
        $payload = ['cmd' => 'reboot'];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/system', $payload);
    }

    /**
     * Disable/enable an access point (using REST).
     *
     * @note - a disabled device is excluded from the dashboard status and device count and its LED and WLAN are turned off
     *       - appears to only be supported for access points
     * @param string $ap_id value of _id for the access point which can be obtained from the device list
     * @param bool $disable true disables the device, false enables the device
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function disable_ap(string $ap_id, bool $disable): bool
    {
        $this->curl_method = 'PUT';

        $payload = ['disabled' => $disable];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/device/' . trim($ap_id), $payload);
    }

    /**
     * Override LED mode for a device (using REST).
     *
     * @param string $device_id value of _id for the device which can be obtained from the device list
     * @param string $override_mode off/on/default; "off" disables the LED of the device,
     *                              "on" enables the LED of the device,
     *                              "default" applies the site-wide setting for device LEDs
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function led_override(string $device_id, string $override_mode): bool
    {
        if (!in_array($override_mode, ['off', 'on', 'default'])) {
            return false;
        }

        $this->curl_method = 'PUT';

        $payload = ['led_override' => $override_mode];

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/rest/device/' . trim($device_id),
            $payload
        );
    }

    /**
     * Toggle the flashing LED of an access point for locating purposes.
     *
     * @note replaces the old set_locate_ap() and unset_locate_ap() methods/functions
     * @param string $mac device MAC address
     * @param bool $enable true enables flashing LED, false disables flashing LED
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function locate_ap(string $mac, bool $enable): bool
    {
        $this->validateMacAddresses($mac);

        $cmd = $enable ? 'set-locate' : 'unset-locate';

        $payload = ['cmd' => $cmd, 'mac' => strtolower($mac)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Toggle LEDs of all the access points ON or OFF.
     *
     * @param bool $enable true switches LEDs of all the access points ON, false switches them OFF
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function site_leds(bool $enable): bool
    {
        $payload = ['led_enabled' => $enable];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/set/setting/mgmt', $payload);
    }

    /**
     * Update access point radio settings.
     *
     * @note only supported on pre-5.X.X controller versions
     * @param string $ap_id the "_id" value for the access point you wish to update
     * @param string $radio radio to update, default=ng
     * @param int $channel channel to apply
     * @param int $ht channel width, default=20
     * @param string $tx_power_mode power level, "low", "medium", or "high"
     * @param int $tx_power transmit power level, default=0
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_ap_radiosettings(string $ap_id, string $radio, int $channel, int $ht, string $tx_power_mode, int $tx_power): bool
    {
        $payload = [
            'radio_table' => [
                'radio'         => $radio,
                'channel'       => $channel,
                'ht'            => $ht,
                'tx_power_mode' => $tx_power_mode,
                'tx_power'      => $tx_power,
            ],
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/upd/device/' . trim($ap_id), $payload);
    }

    /**
     * Assign an access point to another WLAN group.
     *
     * @param string $type_id WLAN type, can be either 'ng' (for WLANs 2G (11n/b/g)) or 'na' (WLANs 5G (11n/a/ac))
     * @param string $device_id _id value of the access point to be modified
     * @param string $group_id _id value of the WLAN group to assign device to
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_ap_wlangroup(string $type_id, string $device_id, string $group_id): bool
    {
        if (!in_array($type_id, ['ng', 'na'])) {
            return false;
        }

        $payload = [
            'wlan_overrides'           => [],
            'wlangroup_id_' . $type_id => $group_id,
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/upd/device/' . trim($device_id), $payload);
    }

    /**
     * Update guest login settings.
     *
     * @note both portal parameters are set to the same value!
     * @param bool $portal_enabled enable/disable the captive portal
     * @param bool $portal_customized enable/disable captive portal customizations
     * @param bool $redirect_enabled enable/disable captive portal redirect
     * @param string $redirect_url url to redirect to, must include the http/https prefix, no trailing slashes
     * @param string $x_password the captive portal (simple) password
     * @param int $expire_number number of units for the authorization expiry
     * @param int $expire_unit number of minutes within a unit (a value 60 is required for hours)
     * @param string $section_id value of _id for the site settings section where key = "guest_access", settings
     *                                  can be obtained using the list_settings() function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_guestlogin_settings(
        bool   $portal_enabled,
        bool   $portal_customized,
        bool   $redirect_enabled,
        string $redirect_url,
        string $x_password,
        int    $expire_number,
        int    $expire_unit,
        string $section_id
    ): bool
    {
        $payload = [
            'portal_enabled'    => $portal_enabled,
            'portal_customized' => $portal_customized,
            'redirect_enabled'  => $redirect_enabled,
            'redirect_url'      => $redirect_url,
            'x_password'        => $x_password,
            'expire_number'     => $expire_number,
            'expire_unit'       => $expire_unit,
            '_id'               => $section_id,
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/set/setting/guest_access/' . $section_id,
            $payload);
    }

    /**
     * Update guest login settings, base.
     *
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              guest logins, must be a (partial) object/array structured in the same manner as is
     *                              returned by list_settings() for the "guest_access" section.
     * @param string $section_id
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_guestlogin_settings_base($payload, string $section_id = ''): bool
    {
        if (!empty($section_id)) {
            $section_id = '/' . $section_id;
        }

        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/set/setting/guest_access' . $section_id,
            $payload
        );
    }

    /**
     * Update IPS/IDS settings, base.
     *
     * @param object|array $payload stdClass object or associative array containing the IPS/IDS settings to apply, must
     *                              be a (partial) object/array structured in the same manner as is returned by
     *                              list_settings() for the "ips" section.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_ips_settings_base($payload): bool
    {
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/set/setting/ips', $payload);
    }

    /**
     * Update "Super Management" settings, base.
     *
     * @param string $settings_id value of _id for the site settings section where key = "super_mgmt", settings
     *                            can be obtained using the list_settings() function
     * @param object|array $payload stdClass object or associative array containing the "Super Management" settings
     *                              to apply, must be a (partial) object/array structured in the same manner as is
     *                              returned by list_settings() for the "super_mgmt" section.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_super_mgmt_settings_base(string $settings_id, $payload): bool
    {
        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/set/setting/super_mgmt/' . trim($settings_id),
            $payload
        );
    }

    /**
     * Update "Super SMTP" settings, base.
     *
     * @param string $settings_id value of _id for the site settings section where key = "super_smtp", settings
     *                            can be obtained using the list_settings() function
     * @param object|array $payload stdClass object or associative array containing the "Super SMTP" settings to
     *                              apply, must be a (partial) object/array structured in the same manner as is
     *                              returned by list_settings() for the "super_smtp" section.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_super_smtp_settings_base(string $settings_id, $payload): bool
    {
        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/set/setting/super_smtp/' . trim($settings_id),
            $payload
        );
    }

    /**
     * Update "Super Controller Identity" settings, base
     *
     * @param string $settings_id value of _id for the site settings section where key = "super_identity",
     *                                  settings can be obtained using the list_settings() function
     * @param object|array $payload stdClass object or associative array containing the "Super Controller Identity"
     *                                  settings to apply, must be a (partial) object/array structured in the same
     *                                  manner as is returned by list_settings() for the "super_identity" section.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_super_identity_settings_base(string $settings_id, $payload): bool
    {
        return $this->fetch_results_boolean(
            '/api/s/' . $this->site . '/set/setting/super_identity/' . trim($settings_id),
            $payload
        );
    }

    /**
     * Rename an access point.
     *
     * @param string $ap_id _id of the access point to rename
     * @param string $ap_name new name to assign to the access point
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function rename_ap(string $ap_id, string $ap_name): bool
    {
        $payload = ['name' => $ap_name];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/upd/device/' . trim($ap_id), $payload);
    }

    /**
     * Move a device to another site.
     *
     * @param string $mac MAC address of the device to move
     * @param string $site_id _id (24 char string) of the site to move the device to
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function move_device(string $mac, string $site_id): bool
    {
        $this->validateMacAddresses($mac);

        $payload = [
            'cmd'  => 'move-device',
            'site' => $site_id,
            'mac'  => strtolower($mac)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Delete a device from the current site.
     *
     * @param string $mac MAC address of the device to delete
     * @return bool true on success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function delete_device(string $mac): bool
    {
        $this->validateMacAddresses($mac);

        $payload = [
            'cmd' => 'delete-device',
            'mac' => strtolower($mac)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/sitemgr', $payload);
    }

    /**
     * Fetch dynamic DNS settings (using REST).
     *
     * @return array|bool containing dynamic DNS settings
     * @throws UnifiApiException
     */
    public function list_dynamicdns()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/dynamicdns');
    }

    /**
     * Create dynamic DNS settings, base (using REST).
     *
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              site, must be a (partial) object/array structured in the same manner as is returned
     *                              by list_dynamicdns() for the site.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function create_dynamicdns($payload): bool
    {
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/dynamicdns', $payload);
    }

    /**
     * Update site dynamic DNS, base (using REST).
     *
     * @param string $dynamicdns_id _id of the settings which can be found with the list_dynamicdns() function
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to
     *                              the site, must be a (partial) object/array structured in the same manner as is
     *                              returned by list_dynamicdns() for the site.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_dynamicdns(string $dynamicdns_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/dynamicdns/' . trim($dynamicdns_id),
            $payload);
    }

    /**
     * Fetch network settings (using REST).
     *
     * @param string $network_id optional, _id value of the network to get settings for
     * @return array|bool containing (non-wireless) networks and their settings
     * @throws UnifiApiException
     */
    public function list_networkconf(string $network_id = '')
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/networkconf/' . trim($network_id));
    }

    /**
     * Create a network (using REST).
     *
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              network, must be a (partial) object structured in the same manner as is returned by
     *                              list_networkconf() for the specific network type. Do not include the _id property,
     *                              it is assigned by the controller and returned upon success.
     * @return array|bool containing a single object with details of the new network on success, else returns false
     * @throws UnifiApiException
     */
    public function create_network($payload)
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/networkconf', $payload);
    }

    /**
     * Update network settings, base (using REST).
     *
     * @param string $network_id the "_id" value for the network you wish to update
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to
     *                              the network, must be a (partial) object/array structured in the same manner as
     *                              is returned by list_networkconf() for the network.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_networksettings_base(string $network_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/networkconf/' . trim($network_id),
            $payload);
    }

    /**
     * Delete a network (using REST).
     *
     * @param string $network_id _id value of the network which can be found with the list_networkconf() function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function delete_network(string $network_id): bool
    {
        $this->curl_method = 'DELETE';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/networkconf/' . trim($network_id));
    }

    /**
     * Fetch wlan settings (using REST).
     *
     * @param string $wlan_id optional, _id value of the wlan to fetch the settings for
     * @return array|bool containing wireless networks and their settings, or an array containing a single wireless network
     *                    when using the <wlan_id> parameter
     * @throws UnifiApiException
     */
    public function list_wlanconf(string $wlan_id = '')
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/wlanconf/' . trim($wlan_id));
    }

    /**
     * Create a WLAN.
     *
     * @param string $name SSID
     * @param string $x_passphrase new pre-shared key, minimal length is 8 characters, maximum length is 63,
     *                             assign a value of null when security = 'open'
     * @param string $usergroup_id user group id that can be found using the list_usergroups() function
     * @param string $wlangroup_id wlan group id that can be found using the list_wlan_groups() function
     * @param boolean $enabled optional, enable/disable wlan
     * @param boolean $hide_ssid optional, hide/unhide wlan SSID
     * @param boolean $is_guest optional, apply guest policies or not
     * @param string $security optional, security type (open, wep, wpapsk, wpaeap)
     * @param string $wpa_mode optional, wpa mode (wpa, wpa2, ..)
     * @param string $wpa_enc optional, encryption (auto, ccmp)
     * @param boolean $vlan_enabled optional, enable/disable VLAN for this wlan (is ignored as of 1.1.73)
     * @param string|null $vlan_id optional, "_id" value of the VLAN to assign to this WLAN, can be found using
     *                                  list_networkconf()
     * @param boolean $uapsd_enabled optional, enable/disable Unscheduled Automatic Power Save Delivery
     * @param boolean $schedule_enabled optional, enable/disable wlan schedule
     * @param array $schedule optional, schedule rules
     * @param array|null $ap_group_ids optional, array of ap group ids, required for UniFi controller versions 6.0.X
     *                                  and higher
     * @param array $payload optional, array of additional parameters (wlan_bands, wpa3_support, etc.)
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function create_wlan(
        string  $name,
        string  $x_passphrase,
        string  $usergroup_id,
        string  $wlangroup_id,
        bool    $enabled = true,
        bool    $hide_ssid = false,
        bool    $is_guest = false,
        string  $security = 'open',
        string  $wpa_mode = 'wpa2',
        string  $wpa_enc = 'ccmp',
        ?bool   $vlan_enabled = null,
        ?string $vlan_id = null,
        bool    $uapsd_enabled = false,
        bool    $schedule_enabled = false,
        array   $schedule = [],
        ?array  $ap_group_ids = null,
        array   $payload = []
    ): bool
    {
        $payload = array_merge($payload, [
            'name'             => trim($name),
            'usergroup_id'     => trim($usergroup_id),
            'wlangroup_id'     => trim($wlangroup_id),
            'enabled'          => $enabled,
            'hide_ssid'        => $hide_ssid,
            'is_guest'         => $is_guest,
            'security'         => trim($security),
            'wpa_mode'         => trim($wpa_mode),
            'wpa_enc'          => trim($wpa_enc),
            'uapsd_enabled'    => $uapsd_enabled,
            'schedule_enabled' => $schedule_enabled,
            'schedule'         => $schedule,
        ]);

        if (!empty($vlan_id)) {
            $payload['networkconf_id'] = $vlan_id;
        }

        if (!empty($x_passphrase) && $security !== 'open') {
            $payload['x_passphrase'] = trim($x_passphrase);
        }

        if (!empty($ap_group_ids)) {
            $payload['ap_group_ids'] = $ap_group_ids;
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/add/wlanconf', $payload);
    }

    /**
     * Update wlan settings, base (using REST).
     *
     * @param string $wlan_id the "_id" value for the WLAN which can be found with the list_wlanconf() function
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              wlan, must be a (partial) object/array structured in the same manner as is returned
     *                              by list_wlanconf() for the wlan.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_wlansettings_base(string $wlan_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/wlanconf/' . trim($wlan_id), $payload);
    }

    /**
     * Update basic wlan settings.
     *
     * @param string $wlan_id the "_id" value for the WLAN which can be found with the list_wlanconf() function
     * @param string $x_passphrase new pre-shared key, minimal length is 8 characters, maximum length is 63,
     *                             is ignored if set to null
     * @param string $name optional, SSID
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_wlansettings(string $wlan_id, string $x_passphrase, string $name = ''): bool
    {
        $payload                 = [];
        $payload['x_passphrase'] = trim($x_passphrase);

        if (!empty($name)) {
            $payload['name'] = trim($name);
        }

        return $this->set_wlansettings_base($wlan_id, $payload);
    }

    /**
     * Disable/Enable wlan
     *
     * @param string $wlan_id the "_id" value for the WLAN which can be found with the list_wlanconf() function
     * @param bool $disable true disables the wlan, false enables it
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function disable_wlan(string $wlan_id, bool $disable): bool
    {
        $action  = !$disable;
        $payload = ['enabled' => $action];

        return $this->set_wlansettings_base($wlan_id, $payload);
    }

    /**
     * Delete a wlan (using REST).
     *
     * @param string $wlan_id the "_id" value for the WLAN which can be found with the list_wlanconf() function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function delete_wlan(string $wlan_id): bool
    {
        $this->curl_method = 'DELETE';
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/wlanconf/' . trim($wlan_id));
    }

    /**
     * Update MAC filter for a wlan.
     *
     * @param string $wlan_id the "_id" value for the WLAN which can be found with the list_wlanconf() function
     * @param string $mac_filter_policy string, "allow" or "deny"; default MAC policy to apply
     * @param bool $mac_filter_enabled true enables the policy, false disables it
     * @param array $macs must contain valid MAC strings to be placed in the MAC filter list,
     *                    replacing existing values. Existing MAC filter list can be obtained through list_wlanconf().
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_wlan_mac_filter(string $wlan_id, string $mac_filter_policy, bool $mac_filter_enabled, array $macs): bool
    {
        if (!in_array($mac_filter_policy, ['allow', 'deny'])) {
            return false;
        }

        $macs = array_map('strtolower', $macs);

        $payload = [
            'mac_filter_enabled' => $mac_filter_enabled,
            'mac_filter_policy'  => $mac_filter_policy,
            'mac_filter_list'    => $macs,
        ];

        return $this->set_wlansettings_base($wlan_id, $payload);
    }

    /**
     * Fetch events.
     *
     * @note Network Application 11.x removed this endpoint, the controller answers with HTTP 404 (api.err.NotFound)
     *       and this method throws a ControllerErrorException. Use get_system_log('all') instead, optionally
     *       filtered by category through the $custom_payload parameter.
     * @param integer $historyhours optional, hours to go back, default value is 720 hours
     * @param integer $start optional, which event number to start with (useful for paging of results), default
     *                       value is 0
     * @param integer $limit optional, number of events to return, default value is 3000
     * @return array|bool containing known events
     * @throws UnifiApiException
     */
    public function list_events(int $historyhours = 720, int $start = 0, int $limit = 3000)
    {
        $payload = [
            '_sort'  => '-time',
            'within' => $historyhours,
            'type'   => null,
            '_start' => $start,
            '_limit' => $limit,
        ];

        return $this->fetch_results('/api/s/' . $this->site . '/stat/event', $payload);
    }

    /**
     * Fetch alarms.
     *
     * @note Network Application 11.x removed this endpoint, the controller answers with HTTP 400 (api.err.InvalidObject)
     *       and this method throws a ControllerErrorException. Use get_system_log('critical') instead.
     * @param array $payload optional, array of flags to filter by
     *                       Example: ["archived" => false, "key" => "EVT_GW_WANTransition"]
     *                       return only unarchived for a specific key
     * @return array|bool containing known alarms
     * @throws UnifiApiException
     */
    public function list_alarms(array $payload = [])
    {
        return $this->fetch_results('/api/s/' . $this->site . '/list/alarm', $payload);
    }

    /**
     * Count alarms.
     *
     * @note Network Application 11.x removed this endpoint, the controller answers with HTTP 400 (api.err.InvalidObject)
     *       and this method throws a ControllerErrorException. Use get_system_log('critical') and its
     *       'total_element_count' instead.
     * @param bool|null $archived optional, if true all alarms are counted, if false only non-archived (active) alarms are
     *                            counted, by default all alarms are counted
     * @return array|bool containing the alarm count
     * @throws UnifiApiException
     */
    public function count_alarms(?bool $archived = null)
    {
        $path_suffix = $archived === false ? '?archived=false' : null;

        return $this->fetch_results('/api/s/' . $this->site . '/cnt/alarm' . $path_suffix);
    }

    /**
     * Archive alarms(s).
     *
     * @note Network Application 11.x removed the alarm endpoints (see list_alarms()), expect this method to fail there
     *       as well.
     * @param string $alarm_id optional, _id of the alarm to archive which can be found with the list_alarms() function,
     *                         by default all alarms are archived
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function archive_alarm(string $alarm_id = ''): bool
    {
        $payload = ['cmd' => 'archive-all-alarms'];

        if (!empty($alarm_id)) {
            $payload = ['_id' => $alarm_id, 'cmd' => 'archive-alarm'];
        }

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/evtmgr', $payload);
    }

    /**
     * Check controller update.
     *
     * @note - triggers an update of the controller's cached, latest known version.
     *       - Network Application 11.x removed this endpoint, the controller answers with HTTP 404 (api.err.NotFound)
     *         and this method throws a ControllerErrorException. The 'update_available' and 'update_downloaded'
     *         properties returned by stat_sysinfo() remain available
     * @return array|bool returns an array with a single object containing details of the current known latest
     *                    controller version info on success, else returns false
     * @throws UnifiApiException
     */
    public function check_controller_update()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/fwupdate/latest-version');
    }

    /**
     * Get the recent firmware update for an UniFi-OS console.
     *
     * @return array|bool returns an array with a single object containing details of the current known latest
     *                    UniFi OS version info on success, else returns false
     * @throws NotAUnifiOsConsoleException|UnifiApiException
     */
    public function get_update_os_console()
    {
        if (!$this->is_unifi_os) {
            throw new NotAUnifiOsConsoleException();
        }

        return $this->fetch_results('/api/firmware/update', null, false, true, false);
    }

    /**
     * Update the OS for an UniFi-OS console.
     *
     * @note triggers an UniFi OS Update in Control Plane > Updates > UniFi OS
     * @return bool true upon success
     * @throws NotAUnifiOsConsoleException|UnifiApiException
     */
    public function update_os_console(): bool
    {
        if (!$this->is_unifi_os) {
            throw new NotAUnifiOsConsoleException();
        }

        $payload = ['persistFullData' => true];

        return $this->fetch_results_boolean('/api/firmware/update', $payload, true, false);
    }

    /**
     * Reboot an UniFi-OS console.
     *
     * @return bool true upon success
     * @throws NotAUnifiOsConsoleException|UnifiApiException
     */
    public function reboot_os_console(): bool
    {
        if (!$this->is_unifi_os) {
            throw new NotAUnifiOsConsoleException();
        }

        $this->curl_method = 'POST';

        return $this->fetch_results_boolean('/api/system/reboot', null, true, false);
    }

    /**
     * Check firmware update.
     *
     * @note triggers a Device Firmware Update in Classic Settings > System settings > Maintenance
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function check_firmware_update(): bool
    {
        $payload = ['cmd' => 'check-firmware-update'];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/productinfo', $payload);
    }

    /**
     * Upgrade a device to the latest firmware.
     *
     * @note updates the device to the latest STABLE firmware known to the controller
     * @param string $mac MAC address of the device to upgrade
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function upgrade_device(string $mac): bool
    {
        $payload = ['mac' => strtolower($mac)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr/upgrade', $payload);
    }

    /**
     * Upgrade all devices of a certain type to the latest firmware.
     *
     * @note updates all devices of the selected type to the latest STABLE firmware known to the controller
     * @param string $type the type of devices to upgrade, must be one of "uap", "usw", "ugw". "uap" is the default.
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function upgrade_all_devices(string $type = 'uap'): bool
    {
        $payload = ['type' => strtolower($type)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr/upgrade-all', $payload);
    }

    /**
     * Upgrade a device to a specific firmware file.
     *
     * @note - updates the device to the firmware file at the given URL
     *       - take great care to select a valid firmware file for the device!
     * @param string $firmware_url URL for the firmware file to upgrade the device to
     * @param string|array $macs MAC address of the device to upgrade or an array of MAC addresses
     * @return bool true upon success
     * @throws UnifiApiException|MacAddressEmptyException|MacAddressInvalidException
     */
    public function upgrade_device_external(string $firmware_url, $macs): bool
    {
        $mac_array = (array)$macs;

        $this->validateMacAddresses($mac_array);

        $payload = [
            'url'  => filter_var($firmware_url, FILTER_SANITIZE_URL),
            'macs' => array_map('strtolower', $mac_array)
        ];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr/upgrade-external', $payload);
    }

    /**
     * Start a rolling upgrade.
     *
     * @note upgrades all UniFi devices to the latest firmware known to the controller in a
     *       staggered/rolling fashion
     * @param array $payload optional, array of device types to upgrade, default is all device types
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function start_rolling_upgrade(array $payload = ['uap', 'usw', 'ugw', 'uxg']): bool
    {
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr/set-rollupgrade', $payload);
    }

    /**
     * Cancel a rolling upgrade.
     *
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function cancel_rolling_upgrade(): bool
    {
        $payload = ['cmd' => 'unset-rollupgrade'];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Fetch firmware versions.
     *
     * @param string $type optional, "available" or "cached", determines which firmware types to return,
     *                     default value is "available"
     * @return array|bool containing firmware versions
     * @throws UnifiApiException
     */
    public function list_firmware(string $type = 'available')
    {
        if (!in_array($type, ['available', 'cached'])) {
            return false;
        }

        $payload = ['cmd' => 'list-' . $type];

        return $this->fetch_results('/api/s/' . $this->site . '/cmd/firmware', $payload);
    }

    /**
     * Power-cycle the PoE output of a switch port.
     *
     * @note - only applies to switches and their PoE ports
     *       - the port must be actually providing power
     * @param string $mac main MAC address of the switch
     * @param int $port_idx port number/index of the port to be affected
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function power_cycle_switch_port(string $mac, int $port_idx): bool
    {
        $payload = ['mac' => strtolower($mac), 'port_idx' => $port_idx, 'cmd' => 'power-cycle'];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Trigger an RF scan by an AP.
     *
     * @param string $mac MAC address of the AP
     * @return bool true upon success
     * @throws UnifiApiException
     */
    public function spectrum_scan(string $mac): bool
    {
        $payload = ['cmd' => 'spectrum-scan', 'mac' => strtolower($mac)];
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/devmgr', $payload);
    }

    /**
     * Check the RF scanning state of an AP.
     *
     * @param string $mac MAC address of the AP
     * @return array|bool containing relevant information (results if available) regarding the RF scanning state of the
     *                    AP
     * @throws UnifiApiException
     */
    public function spectrum_scan_state(string $mac)
    {
        return $this->fetch_results('/api/s/' . $this->site . '/stat/spectrum-scan/' . strtolower(trim($mac)));
    }

    /**
     * Update device settings, base (using REST).
     *
     * @param string $device_id _id of the device which can be found with the list_devices() function
     * @param object|array $payload stdClass object or associative array containing the configuration to apply to the
     *                              device, must be a (partial) object/array structured in the same manner as is returned
     *                              by list_devices() for the device.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_device_settings_base(string $device_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/device/' . trim($device_id), $payload);
    }

    /**
     * Fetch Radius profiles (using REST).
     *
     * @return array|bool objects containing all Radius profiles for the current site
     * @throws UnifiApiException
     */
    public function list_radius_profiles()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/radiusprofile');
    }

    /**
     * Fetch Radius user accounts (using REST).
     *
     * @return array|bool objects containing all Radius accounts for the current site
     * @throws UnifiApiException
     */
    public function list_radius_accounts()
    {
        return $this->fetch_results('/api/s/' . $this->site . '/rest/account');
    }

    /**
     * Create a Radius user account (using REST).
     *
     * @param string $name name for the new account
     * @param string $x_password password for the new account
     * @param int|null $tunnel_type optional, must be one of the following values:
     *                              1      Point-to-Point Tunneling Protocol (PPTP)
     *                              2      Layer Two Forwarding (L2F)
     *                              3      Layer Two Tunneling Protocol (L2TP)
     *                              4      Ascend Tunnel Management Protocol (ATMP)
     *                              5      Virtual Tunneling Protocol (VTP)
     *                              6      IP Authentication Header in the Tunnel-mode (AH)
     *                              7      IP-in-IP Encapsulation (IP-IP)
     *                              8      Minimal IP-in-IP Encapsulation (MIN-IP-IP)
     *                              9      IP Encapsulating Security Payload in the Tunnel-mode (ESP)
     *                              10     Generic Route Encapsulation (GRE)
     *                              11     Bay Dial Virtual Services (DVS)
     *                              12     IP-in-IP Tunneling
     *                              13     Virtual LANs (VLAN)
     * @param int|null $tunnel_medium_type optional, must be one of the following values:
     *                                     1      IPv4 (IP version 4)
     *                                     2      IPv6 (IP version 6)
     *                                     3      NSAP
     *                                     4      HDLC (8-bit multidrop)
     *                                     5      BBN 1822
     *                                     6      802 (includes all 802 media plus Ethernet "canonical format")
     *                                     7      E.163 (POTS)
     *                                     8      E.164 (SMDS, Frame Relay, ATM)
     *                                     9      F.69 (Telex)
     *                                     10     X.121 (X.25, Frame Relay)
     *                                     11     IPX
     *                                     12     Appletalk
     *                                     13     Decnet IV
     *                                     14     Banyan Vines
     *                                     15     E.164 with NSAP format subaddress
     * @param string|null $vlan optional, VLAN to assign to the account
     * @return bool|array containing a single object for the newly created account upon success, else returns false
     * @throws UnifiApiException
     */
    public function create_radius_account(
        string  $name,
        string  $x_password,
        ?int    $tunnel_type = null,
        ?int    $tunnel_medium_type = null,
        ?string $vlan = null
    )
    {
        $tunnel_type_values        = [null, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13];
        $tunnel_medium_type_values = [null, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];

        if (
            !in_array($tunnel_type, $tunnel_type_values) ||
            !in_array($tunnel_medium_type, $tunnel_medium_type_values) ||
            ($tunnel_type xor $tunnel_medium_type)
        ) {
            return false;
        }

        $payload = [
            'name'       => $name,
            'x_password' => $x_password,
        ];

        if (!is_null($tunnel_type)) {
            $payload['tunnel_type'] = $tunnel_type;
        }

        if (!is_null($tunnel_medium_type)) {
            $payload['tunnel_medium_type'] = $tunnel_medium_type;
        }

        if (!is_null($vlan)) {
            $payload['vlan'] = $vlan;
        }

        return $this->fetch_results('/api/s/' . $this->site . '/rest/account', $payload);
    }

    /**
     * Update a Radius account, base (using REST).
     *
     * @param string $account_id _id of the account which can be found with the list_radius_accounts() function
     * @param object|array $payload stdClass object or associative array containing the new profile to apply to the
     *                              account, must be a (partial) object/array structured in the same manner as is
     *                              returned by list_radius_accounts() for the account.
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_radius_account_base(string $account_id, $payload): bool
    {
        $this->curl_method = 'PUT';

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/account/' . trim($account_id), $payload);
    }

    /**
     * Delete a Radius account (using REST).
     *
     * @param string $account_id _id of the account which can be found with the list_radius_accounts() function
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function delete_radius_account(string $account_id): bool
    {
        $this->curl_method = 'DELETE';
        return $this->fetch_results_boolean('/api/s/' . $this->site . '/rest/account/' . trim($account_id));
    }

    /**
     * Execute specific stats command.
     *
     * @param string $command command to execute, known valid values:
     *                        'reset-dpi', resets all DPI counters for the current site,
     *                        to be extended in the future
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function cmd_stat(string $command): bool
    {
        if ($command != 'reset-dpi') {
            return false;
        }

        $payload = ['cmd' => trim($command)];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/cmd/stat', $payload);
    }

    /**
     * Toggle Element Adoption ON or OFF.
     *
     * @param bool $enable true enables Element Adoption, false disables Element Adoption
     * @return bool true on success
     * @throws UnifiApiException
     */
    public function set_element_adoption(bool $enable): bool
    {
        $payload = ['enabled' => $enable];

        return $this->fetch_results_boolean('/api/s/' . $this->site . '/set/setting/element_adopt', $payload);
    }

    /**
     * Fetch system log entries.
     *
     * @note - defaults to the past 7*24 hours
     *       - results are paged; use $page_number to iterate over pages and $page_size to set page size
     *       - 'all' returns every entry regardless of class and can be narrowed with a 'categories' array in
     *         $custom_payload, e.g. ['categories' => ['CLIENT_DEVICES', 'INTERNET_AND_WAN']]; known categories are
     *         'AUDIT', 'CLIENT_DEVICES', 'SOFTWARE_UPDATES', 'INTERNET_AND_WAN'. Entries carry 'category',
     *         'key', 'severity', 'message_raw', 'parameters' and 'timestamp' (milliseconds)
     *       - on Network Application 11.x 'all' replaces list_events(), 'threat-alert' replaces stat_ips_events()
     *         and 'critical' replaces list_alarms(); the 'triggers' class no longer exists there (HTTP 404)
     * @param string $class optional, class of the system log entries to fetch, known valid values:
     *                      'all', 'critical', 'device-alert', 'next-ai-alert', 'vpn-alert', 'admin-activity',
     *                      'update-alert', 'client-alert', 'threat-alert', 'triggers' (Network Application 10.x and
     *                      older only), default value is 'device-alert'
     * @param ?int $start optional, start time in milliseconds since the Unix epoch
     * @param ?int $end optional, end time in milliseconds since the Unix epoch
     * @param int $page_number optional, page number to fetch, default value is 0 (first page)
     * @param int $page_size optional, number of entries to fetch per page, default value is 100
     * @param array $custom_payload optional, an array of additional parameters to pass with the request. Is merged
     *                              with the default payload array constructed by this method using array_merge().
     * @return array array containing results from the selected system log section/class.
     *               The 'data' key in the returned array contains the actual system log entries.
     *               The returned array also contains the page number and size, and the total number of entries
     *               available.
     * @throws UnifiApiException
     */
    public function get_system_log(string $class = 'device-alert', ?int $start = null, ?int $end = null, int $page_number = 0, int $page_size = 100, array $custom_payload = [])
    {
        $end   = empty($end) ? time() * 1000  : $end;
        $start = empty($start) ? $end - (7 * 24 * 3600 * 1000) : $start;

        $payload = [
            'pageNumber'    => $page_number,
            'pageSize'      => $page_size,
            'timestampFrom' => $start,
            'timestampTo'   => $end,
        ];

        switch ($class) {
            case 'next-ai-alert':
                $payload['nextAiCategory'] = ['CLIENT', 'DEVICE', 'INTERNET', 'VPN'];
                break;
            case 'admin-activity':
                $payload['activity_keys'] = ['ACCESSED_NETWORK_WEB', 'ACCESSED_NETWORK_IOS', 'ACCESSED_NETWORK_ANDROID'];
                $payload['change_keys']   = ['CLIENT', 'DEVICE', 'HOTSPOT', 'INTERNET', 'NETWORK', 'PROFILE', 'ROUTING', 'SECURITY', 'SYSTEM', 'VPN', 'WIFI'];
                break;
            case 'update-alert':
                $payload['systemLogDeviceTypes'] = ['GATEWAYS', 'SWITCHES', 'ACCESS_POINT', 'SMART_POWER', 'BUILDING_TO_BUILDING_BRIDGES', 'UNIFI_LTE'];
                break;
            case 'client-alert':
                $payload['clientType']               = ['GUEST', 'TELEPORT', 'VPN', 'WIRELESS', 'RADIUS', 'WIRED'];
                $payload['guestAuthorizationMethod'] = ['FACEBOOK_SOCIAL_GATEWAY', 'FREE_TRIAL', 'GOOGLE_SOCIAL_GATEWAY', 'NONE', 'PASSWORD', 'PAYMENT', 'RADIUS', 'VOUCHER'];
                break;
            case 'threat-alert':
                $payload['threatTypes'] = ['HONEYPOT', 'THREAT'];
                break;
            case 'triggers':
                $payload['triggerTypes'] = ['TRAFFIC_RULE', 'TRAFFIC_ROUTE', 'FIREWALL_RULE'];
                break;
        }

        return $this->fetch_results('/v2/api/site/' . $this->site . '/system-log/' . $class, array_merge($payload, $custom_payload));
    }

    /**
     * Get a list of all DNS records.
     *
     * @return array|null The list of DNS records, or null on failure.
     * @throws UnifiApiException If the request fails.
     */
    public function list_dns_records(): ?array
    {
        return $this->fetch_results('/v2/api/site/' . $this->site . '/static-dns');
    }

    /**
     * Create a new DNS record.
     *
     * @param string $record_type The DNS record type, can be A, AAAA, MX, TXT, SRV, NS (for forwarding)
     * @param string $value The value of the DNS record (e.g., IP address for A records or DNS server address for NS records).
     * @param string $key The domain name or subdomain for the DNS record.
     * @param int|null $ttl Time-to-Live value for the record (leave null to set to "auto").
     * @param bool $enabled Whether the DNS record is enabled.
     * @throws InvalidArgumentException If an unsupported record type is provided.
     * @throws UnifiApiException If the request fails.
     * @return object|null The response from the API, or null on failure.
     */
    public function create_dns_record(string $record_type, string $value, string $key, ?int $ttl = null, bool $enabled = true): ?object
    {
        if (!in_array($record_type, ['A', 'AAAA', 'MX', 'TXT', 'SRV', 'NS'])) {
            throw new InvalidArgumentException('Invalid record type: ' . $record_type);
        }

        $payload = [
            'record_type' => $record_type,
            'value'       => $value,
            'key'         => $key,
            'enabled'     => $enabled,
        ];

        if ($ttl !== null) {
            $payload['ttl'] = $ttl;
        }

        return $this->fetch_results( '/v2/api/site/' . $this->site . '/static-dns', $payload);
    }

    /**
     * Delete a DNS record.
     *
     * @param string $record_id The ID of the DNS record to delete.
     * @return bool True if the deletion was successful, false otherwise.
     * @throws UnifiApiException If the request fails.
     */
    public function delete_dns_record(string $record_id): bool
    {
        $this->curl_method = 'DELETE';

        return $this->fetch_results_boolean('/v2/api/site/' . $this->site . '/static-dns/' . $record_id);
    }

    /**
     * Get a list of all UniFi device models present in the current site.
     *
     * @note This endpoint is available in Network Application/Controller version 9.2.x onwards.
     * @return object|null An object, or null on failure. The `model_list` property of the `results` object contains an
     *                     array of device models.
     * @throws UnifiApiException
     */
    public function list_models(): ?object
    {
        return $this->fetch_results('/v2/api/site/' . $this->site . '/models');
    }

    /**
     * List device states.
     *
     * @note this function returns a partial implementation of the codes listed at this URL:
     * @see https://help.ui.com/hc/en-us/articles/205231710-UniFi-UAP-Status-Meaning-Definitions
     * @return array containing translations of UniFi device "state" values to humanized form
     */
    public function list_device_states(): array
    {
        return [
            0  => 'offline',
            1  => 'connected',
            2  => 'pending adoption',
            4  => 'updating',
            5  => 'provisioning',
            6  => 'unreachable',
            7  => 'adopting',
            9  => 'adoption error',
            10 => 'adoption failed',
            11 => 'isolated',
        ];
    }

    /**
     * Custom API request.
     *
     * @note Only use this method when you fully understand the behavior of the UniFi controller API.
     *       No input validation performed, to be used with care!
     * @param string $path suffix of the URL (following the port number) to pass request to, *must* start with
     *                     a "/" character
     * @param string $method optional, HTTP request type, can be GET (default), POST, PUT, PATCH, or DELETE
     * @param object|array|null $payload optional, stdClass object or associative array containing the payload to pass
     * @param string $return optional, string; determines how to return results, when "boolean" the method must
     *                       return a boolean result or "array" when the method must return an array (default)
     * @param bool $prefix_path optional, determines if the path should be prefixed for UniFi OS consoles
     * @return bool|array returns results as requested, returns false on incorrect parameters
     * @throws UnifiApiException
     */
    public function custom_api_request(string $path, string $method = 'GET', $payload = null, string $return = 'array', bool $prefix_path = true)
    {
        if (!in_array($method, self::CURL_METHODS_ALLOWED)) {
            return false;
        }

        if (strpos($path, '/') !== 0) {
            return false;
        }

        $this->curl_method = $method;

        if ($return === 'array') {
            return $this->fetch_results($path, $payload, false, true, $prefix_path);
        }

        if ($return === 'boolean') {
            return $this->fetch_results_boolean($path, $payload, true, $prefix_path);
        }

        return false;
    }

    /****************************************************************
     * Deprecated functions from here, Exceptions will be thrown
     ****************************************************************/

    /**
     * @deprecated Use list_devices() instead
     * @throws MethodDeprecatedException
     */
    public function list_aps()
    {
        throw new MethodDeprecatedException('Function list_aps() has been deprecated, use list_devices() instead.');
    }

    /**
     * @deprecated Use locate_ap() instead
     * @throws MethodDeprecatedException
     */
    public function set_locate_ap()
    {
        throw new MethodDeprecatedException('Function set_locate_ap() has been deprecated, use locate_ap() instead.');
    }

    /**
     * @deprecated Use locate_ap() instead
     * @throws MethodDeprecatedException
     */
    public function unset_locate_ap(): bool
    {
        throw new MethodDeprecatedException('Function unset_locate_ap() has been deprecated, use locate_ap() instead.');
    }

    /**
     * @deprecated Use site_leds() instead
     * @throws MethodDeprecatedException
     */
    public function site_ledson(): bool
    {
        throw new MethodDeprecatedException('Function site_ledson() has been deprecated, use site_leds() instead.');
    }

    /**
     * @deprecated Use site_leds() instead
     * @throws MethodDeprecatedException
     */
    public function site_ledsoff(): bool
    {
        throw new MethodDeprecatedException('Function site_ledsoff() has been deprecated, use site_leds() instead.');
    }

    /**
     * @deprecated Use restart_device() instead
     * @throws MethodDeprecatedException
     */
    public function restart_ap(): bool
    {
        throw new MethodDeprecatedException('Function restart_ap() has been deprecated, use restart_device() instead.');
    }

    /****************************************************************
     * setter/getter functions from here:
     ****************************************************************/

    /**
     * Get the version of the Class.
     *
     * @return string semver compatible version of this class
     *                https://semver.org/
     */
    public function get_class_version(): string
    {
        return self::CLASS_VERSION;
    }

    /**
     * Modify the private property $site.
     *
     * @note this method is useful to switch between sites
     * @param string $site must be the short site name of a site to which the
     *                     provided credentials have access
     * @return string the new (short) site name
     * @throws InvalidSiteNameException
     */
    public function set_site(string $site): string
    {
        $this->check_site($site);
        $this->site = trim($site);

        return $this->site;
    }

    /**
     * Get the private property $site.
     *
     * @return string the current (short) site name
     */
    public function get_site(): string
    {
        return $this->site;
    }

    /**
     * Set debug mode.
     *
     * @param bool $enable true enables debug mode, false disables debug mode
     * @return bool false when a non-boolean parameter was passed
     */
    public function set_debug(bool $enable): bool
    {
        $this->debug = $enable;

        return true;
    }

    /**
     * Get the private property $debug.
     *
     * @return bool the current boolean value for $debug
     */
    public function get_debug(): bool
    {
        return $this->debug;
    }

    /**
     * Get last raw results.
     *
     * @param boolean $return_json true returns the results in "pretty printed" JSON format,
     *                             false returns PHP stdClass Object format (default)
     * @return false|string|object|null the raw results as returned by the controller API
     */
    public function get_last_results_raw(bool $return_json = false)
    {
        if (!is_null($this->last_results_raw)) {
            if ($return_json) {
                return json_encode($this->last_results_raw, JSON_PRETTY_PRINT);
            }

            return $this->last_results_raw;
        }

        return false;
    }

    /**
     * Get the last error message.
     *
     * @return string the error message of the last method called in PHP stdClass Object format, an empty string when
     *                none available
     */
    public function get_last_error_message(): string
    {
        return $this->last_error_message;
    }

    /**
     * Get Cookie from UniFi controller (singular and plural for backward compatibility).
     *
     * @note - When the results from this method are stored in $_SESSION[$this->unificookie_name], the Class initially
     *         does not log in to the controller when a subsequent request is made using a new instance.
     *       - This speeds up the overall request considerably.
     *       - Only when the subsequent request fails (e.g. cookies have expired) will a new login be
     *         executed and the value of $_SESSION[$this->unificookie_name] is updated.
     *       - To force the Class instance to log out automatically upon destruct, call logout() or unset.
     * @return string the UniFi controller cookie
     */
    public function get_cookie(): string
    {
        return $this->cookies;
    }

    public function get_cookies(): string
    {
        return $this->cookies;
    }

    /**
     * Get the Unix timestamp of the latest cookie creation.
     *
     * @return int
     */
    public function get_cookies_created_at(): int
    {
        return $this->cookies_created_at;
    }

    /**
     * Set the value for the private property $cookies and update $cookies_created_at timestamp.
     *
     * @param string $cookies_value new value for $cookies
     */
    public function set_cookies(string $cookies_value)
    {
        $this->cookies            = $cookies_value;
        $this->cookies_created_at = time();
    }

    /**
     * Get the current value of the private property $unificookie_name.
     *
     * @return string current value of $unificookie_name
     */
    public function get_unificookie_name(): string
    {
        return $this->unificookie_name;
    }

    /**
     * Get current request method.
     *
     * @return string request type
     */
    public function get_curl_method(): string
    {
        return $this->curl_method;
    }

    /**
     * Set request method.
     *
     * @param string $curl_method a valid HTTP request method
     * @return string the new value of the private property $curl_method
     * @throws InvalidCurlMethodException when an invalid cURL method is provided
     */
    public function set_curl_method(string $curl_method): string
    {
        if (!in_array($curl_method, self::CURL_METHODS_ALLOWED)) {
            throw new InvalidCurlMethodException();
        }

        $this->curl_method = $curl_method;

        return $this->curl_method;
    }

    /**
     * Get value for cURL option CURLOPT_SSL_VERIFYPEER.
     *
     * https://curl.haxx.se/libcurl/c/CURLOPT_SSL_VERIFYPEER.html
     *
     * @return bool value of private property $ssl_verify_peer (cURL option CURLOPT_SSL_VERIFYPEER)
     */
    public function get_curl_ssl_verify_peer(): bool
    {
        return $this->curl_ssl_verify_peer;
    }

    /**
     * Set value for cURL option CURLOPT_SSL_VERIFYPEER.
     *
     * https://curl.haxx.se/libcurl/c/CURLOPT_SSL_VERIFYPEER.html
     *
     * @param bool $curl_ssl_verify_peer should be 0/false or 1/true
     * @return bool whether the request was successful or not
     */
    public function set_curl_ssl_verify_peer(bool $curl_ssl_verify_peer): bool
    {
        $this->curl_ssl_verify_peer = $curl_ssl_verify_peer;

        return true;
    }

    /**
     * Get value for cURL option CURLOPT_SSL_VERIFYHOST.
     *
     * https://curl.haxx.se/libcurl/c/CURLOPT_SSL_VERIFYHOST.html
     *
     * @return int value of private property $ssl_verify_peer (cURL option CURLOPT_SSL_VERIFYHOST)
     */
    public function get_curl_ssl_verify_host(): int
    {
        return $this->curl_ssl_verify_host;
    }

    /**
     * Set value for cURL option CURLOPT_SSL_VERIFYHOST.
     *
     * https://curl.haxx.se/libcurl/c/CURLOPT_SSL_VERIFYHOST.html
     *
     * @param int $curl_ssl_verify_host should be 0, 1 or 2
     * @return bool whether the request was successful or not
     */
    public function set_curl_ssl_verify_host(int $curl_ssl_verify_host): bool
    {
        if (!in_array($curl_ssl_verify_host, [0, 1, 2])) {
            return false;
        }

        $this->curl_ssl_verify_host = $curl_ssl_verify_host;

        return true;
    }

    /**
     * Is the current controller UniFi OS-based?
     *
     * @return bool whether the current controller is UniFi OS-based or not
     */
    public function get_is_unifi_os(): bool
    {
        return $this->is_unifi_os;
    }

    /**
     * Set value for private property $is_unifi_os.
     *
     * @param bool $is_unifi_os the new value
     * @return bool whether the request was successful or not
     */
    public function set_is_unifi_os(bool $is_unifi_os): bool
    {
        $this->is_unifi_os = $is_unifi_os;

        return true;
    }

    /**
     * Enable API key authentication. When set, the client uses stateless API key auth instead of
     * username/password login. API keys are only supported on UniFi OS-based controllers.
     *
     * @param string $api_key the API key generated in the UniFi OS console
     * @throws InvalidArgumentException when an empty API key is provided
     */
    public function set_api_key(string $api_key): void
    {
        $api_key = trim($api_key);
        if (empty($api_key)) {
            throw new InvalidArgumentException('API key cannot be empty');
        }

        $this->api_key      = $api_key;
        $this->is_unifi_os  = true;
        $this->is_logged_in = true;
    }

    /**
     * Get the current API key value.
     *
     * @return string the current API key, empty string if not set
     */
    public function get_api_key(): string
    {
        return $this->api_key;
    }

    /**
     * Check whether the client is using API key authentication.
     *
     * @return bool true when API key mode is active
     */
    protected function is_api_key_mode(): bool
    {
        return !empty($this->api_key);
    }

    /**
     * Create a Client instance configured for Site Manager proxy mode.
     *
     * All API requests are routed through the Ubiquiti Site Manager cloud proxy at api.ui.com
     * instead of connecting directly to a controller. No login() call is needed.
     *
     * @note The console must be online, running firmware >= 5.0.3, and accessible to the API key owner.
     *       Non-organization API keys can only access the key owner's consoles.
     *       Organization API keys can access any console within the organization.
     * @param string $console_id the console host ID, visible in the unifi.ui.com URL:
     *                           https://unifi.ui.com/consoles/{console_id}/network/default/dashboard
     * @param string $api_key Site Manager API key (not the local controller API key)
     * @param string $site optional, short site name, defaults to 'default'
     * @return static a fully configured proxy-mode client instance
     * @throws InvalidArgumentException when $console_id or $api_key is empty
     */
    public static function connect_via_site_manager(string $console_id, string $api_key, string $site = 'default')
    {
        $instance = new static('', '', 'https://127.0.0.1:8443', $site);
        $instance->enable_site_manager_proxy($console_id, $api_key);

        return $instance;
    }

    /**
     * Enable Site Manager proxy mode.
     *
     * When enabled, all API requests are routed through the Ubiquiti Site Manager cloud proxy
     * (api.ui.com) using the connector endpoint. The client becomes stateless — no login/logout
     * or CSRF token management is needed.
     *
     * @note The console must be online, running firmware >= 5.0.3, and accessible to the API key owner.
     * @param string $console_id the console host ID
     * @param string $api_key Site Manager API key
     * @throws InvalidArgumentException when $console_id or $api_key is empty
     */
    public function enable_site_manager_proxy(string $console_id, string $api_key): void
    {
        $console_id = trim($console_id);
        $api_key    = trim($api_key);

        if (empty($console_id)) {
            throw new InvalidArgumentException('Console ID cannot be empty');
        }

        if (empty($api_key)) {
            throw new InvalidArgumentException('Site Manager API key cannot be empty');
        }

        $this->is_site_manager_proxy   = true;
        $this->site_manager_console_id = $console_id;
        $this->site_manager_api_key    = $api_key;
        $this->is_unifi_os             = true;
        $this->is_logged_in            = true;
    }

    /**
     * Disable Site Manager proxy mode.
     *
     * After disabling, the client must be re-configured (login, set_api_key, etc.) before
     * making direct API calls.
     */
    public function disable_site_manager_proxy(): void
    {
        $this->is_site_manager_proxy   = false;
        $this->site_manager_console_id = '';
        $this->site_manager_api_key    = '';
        $this->is_unifi_os             = false;
        $this->is_logged_in            = false;
    }

    /**
     * Check whether Site Manager proxy mode is enabled.
     *
     * @return bool true when proxy mode is active
     */
    public function is_site_manager_proxy_enabled(): bool
    {
        return $this->is_site_manager_proxy;
    }

    /**
     * Get the current Site Manager console ID.
     *
     * @return string the console ID, empty string if not set
     */
    public function get_site_manager_console_id(): string
    {
        return $this->site_manager_console_id;
    }

    /**
     * Set value for the private property $connect_timeout.
     *
     * @param int $timeout new value for $connect_timeout in seconds
     * @return bool whether the request was successful or not
     */
    public function set_connection_timeout(int $timeout): bool
    {
        $this->curl_connect_timeout = $timeout;

        return true;
    }

    /**
     * Get the current value of the private property $connect_timeout.
     *
     * @return int current value of $connect_timeout
     */
    public function get_connection_timeout(): int
    {
        return $this->curl_connect_timeout;
    }

    /**
     * Set value for the private property $request_timeout.
     *
     * @param int $timeout new value for $request_timeout in seconds
     * @return bool whether the request was successful or not
     */
    public function set_curl_request_timeout(int $timeout): bool
    {
        $this->curl_request_timeout = $timeout;

        return true;
    }

    /**
     * Get the current value of the private property $request_timeout.
     *
     * @return int current value of $request_timeout
     */
    public function get_curl_request_timeout(): int
    {
        return $this->curl_request_timeout;
    }

    /**
     * Set the value for the private property $curl_http_version.
     *
     * @note As of cURL version 7.62.0 the default value is CURL_HTTP_VERSION_2TLS which may cause issues,
     *       this method allows you to set the value to CURL_HTTP_VERSION_1_1 when needed.
     * @param int $http_version new value for $curl_http_version, CURL_HTTP_VERSION_1_1 int(2) or
     *                          CURL_HTTP_VERSION_2TLS int(4) are recommended
     * @return bool whether the request was successful or not
     * @see https://curl.se/libcurl/c/CURLOPT_HTTP_VERSION.html
     */
    public function set_curl_http_version(int $http_version): bool
    {
        $this->curl_http_version = $http_version;

        return true;
    }

    /**
     * Get the current value of the private property $curl_http_version.
     *
     * @return int the current value of $request_timeout, can be CURL_HTTP_VERSION_1_1 int(2) or
     *             CURL_HTTP_VERSION_2TLS int(4)
     * @see https://curl.se/libcurl/c/CURLOPT_HTTP_VERSION.html
     */
    public function get_curl_http_version(): int
    {
        return $this->curl_http_version;
    }

    /****************************************************************
     * private and protected functions from here:
     ****************************************************************/

    /**
     * Fetch results; execute the cURL request and return results.
     *
     * @param string $path request path
     * @param object|array|null $payload optional, PHP associative array or stdClass Object, payload to pass with the
     *                                   request
     * @param boolean $boolean optional, whether the method should return a boolean result, else return
     *                         the "data" array
     * @param boolean $login_required optional, whether the method requires to be logged in or not
     * @param bool $prefix_path optional, determines if the path should be prefixed for UniFi OS consoles
     * @return bool|array|object returns an array with the "data" array on success, returns boolean if $boolean is true
     * @throws LoginRequiredException when login is required but the client is not logged in
     * @throws ControllerErrorException when the controller returns an error in its response
     * @throws JsonDecodeException when the response cannot be decoded
     * @throws CurlGeneralErrorException|CurlTimeoutException|LoginFailedException|ConsoleOfflineException
     */
    protected function fetch_results(
        string $path,
               $payload = null,
        bool   $boolean = false,
        bool   $login_required = true,
        bool   $prefix_path = true
    )
    {
        /** Guard clause to check if logged in when needed. */
        if ($login_required && !$this->is_logged_in) {
            throw new LoginRequiredException();
        }

        $this->last_results_raw = $this->exec_curl($path, $payload, $prefix_path);

        if (is_string($this->last_results_raw)) {
            $response = json_decode($this->last_results_raw);

            if (!empty($this->last_results_raw)) {
                $this->get_json_last_error();
            }

            if (isset($response->meta->rc)) {
                if ($response->meta->rc === 'ok') {
                    $this->last_error_message = '';
                    if (isset($response->data) && is_array($response->data) && !$boolean) {
                        return $response->data;
                    }

                    return true;
                }

                /**
                 * An error occurred
                 */
                if ($response->meta->rc === 'error') {
                    $this->last_error_message = 'An unknown error was returned by the controller.';

                    /** set $this->set last_error_message if the returned error message is available */
                    if (isset($response->meta->msg)) {
                        $this->last_error_message = $response->meta->msg;
                    }

                    throw new ControllerErrorException('Error message: ' . $this->last_error_message, $this->last_error_message, $response);
                }
            }

            /** Deal with a response coming from the new v2 API. */
            if (strpos($path, '/v2/api/') === 0) {
                if (isset($response->errorCode)) {
                    $this->last_error_message = 'An unknown error was returned by an API v2 endpoint.';
                    if (isset($response->message)) {
                        $this->last_error_message = $response->message;
                    }

                    throw new ControllerErrorException('Error code: ' . $response->errorCode . ', message: ' . $this->last_error_message, $response->errorCode, $response);
                }

                /**
                 * A boolean result was requested: v2 endpoints answer a successful DELETE with an empty body, which
                 * decodes to null and must not be returned from fetch_results_boolean().
                 */
                if ($boolean) {
                    return true;
                }

                return $response;
            }

            /** Deal with a responses from an UniFi OS console */
            if (strpos($path, '/api/') === 0) {
                if (isset($response->code)) {
                    $this->last_error_message = 'An unknown error was returned by an UniFi OS endpoint.';
                    if (isset($response->message)) {
                        $this->last_error_message = $response->message;
                    }

                    throw new ControllerErrorException('Error code: ' . $response->code . ', message: ' . $this->last_error_message, $response->code, $response);
                }

                if (is_object($response) && !$boolean) {
                    return [$response];
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Fetch results where output should be boolean (true/false); execute the cURL request and return a boolean value.
     *
     * @param string $path request path
     * @param object|array|null $payload optional, PHP associative array or stdClass Object, payload to pass with the
     *                                   request
     * @param bool $login_required optional, whether the method requires to be logged in or not
     * @param bool $prefix_path optional, determines if the path should be prefixed for UniFi OS consoles
     * @return bool true on success
     * @throws UnifiApiException see fetch_results()
     */
    protected function fetch_results_boolean(
        string $path,
               $payload = null,
        bool   $login_required = true,
        bool   $prefix_path = true
    ): bool
    {
        return $this->fetch_results($path, $payload, true, $login_required, $prefix_path);
    }

    /**
     * Capture the latest JSON error and throw an Exception.
     *
     * @return bool true, if no error occurred
     * @throws JsonDecodeException when a JSON error occurred
     */
    protected function get_json_last_error(): bool
    {
        $error = 'Unknown JSON error occurred';
        switch (json_last_error()) {
            case JSON_ERROR_NONE:
                /** JSON is valid, no error has occurred and return true early */
                return true;
            case JSON_ERROR_DEPTH:
                $error = 'The maximum stack depth has been exceeded';
                break;
            case JSON_ERROR_STATE_MISMATCH:
                $error = 'Invalid or malformed JSON';
                break;
            case JSON_ERROR_CTRL_CHAR:
                $error = 'Control character error, possibly incorrectly encoded';
                break;
            case JSON_ERROR_SYNTAX:
                $error = 'Syntax error, malformed JSON';
                break;
            case JSON_ERROR_UTF8:
                /** PHP >= 5.3.3 */
                $error = 'Malformed UTF-8 characters, possibly incorrectly encoded';
                break;
            case JSON_ERROR_RECURSION:
                /** PHP >= 5.5.0 */
                $error = 'One or more recursive references in the value to be encoded';
                break;
            case JSON_ERROR_INF_OR_NAN:
                /** PHP >= 5.5.0 */
                $error = 'One or more NAN or INF values in the value to be encoded';
                break;
            case JSON_ERROR_UNSUPPORTED_TYPE:
                $error = 'A value of a type that cannot be encoded was given';
                break;
        }

        /** Check whether we have PHP >= 7.0.0. */
        if (defined('JSON_ERROR_INVALID_PROPERTY_NAME') && defined('JSON_ERROR_UTF16')) {
            switch (json_last_error()) {
                case JSON_ERROR_INVALID_PROPERTY_NAME:
                    $error = 'A property name that cannot be encoded was given';
                    break;
                case JSON_ERROR_UTF16:
                    $error = 'Malformed UTF-16 characters, possibly incorrectly encoded';
                    break;
            }
        }

        throw new JsonDecodeException('JSON decode error: ' . $error);
    }

    /**
     * Validate the submitted base URL.
     *
     * @param string $baseurl the base URL to validate
     * @return bool true if base URL is a valid URL
     * @throws InvalidBaseUrlException when an invalid base URL is provided
     */
    protected function check_base_url(string $baseurl): bool
    {
        if (!filter_var($baseurl, FILTER_VALIDATE_URL) || substr($baseurl, -1) === '/') {
            throw new InvalidBaseUrlException();
        }

        return true;
    }


    /**
     * Validate one or more MAC addresses.
     *
     * @param string|array $macs a single MAC address as a string or an array of MAC addresses
     * @return void
     * @throws MacAddressEmptyException when no MAC address is provided
     * @throws MacAddressInvalidException when an invalid MAC address is provided
     */
    protected function validateMacAddresses($macs): void
    {
        if (empty($macs)) {
            throw new MacAddressEmptyException();
        }

        if (is_array($macs)) {
            foreach ($macs as $mac) {
                if (empty($mac)) {
                    throw new MacAddressEmptyException();
                }
                if (!filter_var($mac, FILTER_VALIDATE_MAC)) {
                    throw new MacAddressInvalidException();
                }
            }
        } else {
            if (!filter_var($macs, FILTER_VALIDATE_MAC)) {
                throw new MacAddressInvalidException();
            }
        }
    }




    /**
     * Check the (short) site name.
     *
     * @param string $site the (short) site name to check
     * @return bool true if (short) site name is valid, else returns false
     * @throws InvalidSiteNameException when an invalid site name is provided
     */
    protected function check_site(string $site): bool
    {
        if ($this->debug && preg_match('/\s/', $site)) {
            throw new InvalidSiteNameException();
        }

        return true;
    }

    /**
     * Update the unificookie if sessions are enabled.
     *
     * @return bool returns true when unificookie was updated, else returns false
     */
    protected function update_unificookie(): bool
    {
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION[$this->unificookie_name]) && !empty($_SESSION[$this->unificookie_name])) {
            $this->cookies            = $_SESSION[$this->unificookie_name];
            $this->cookies_created_at = time();

            /** if the cookie contains a JWT, this is a UniFi OS controller */
            if (strpos($this->cookies, 'TOKEN') !== false) {
                $this->is_unifi_os = true;
            }

            return true;
        }

        return false;
    }

    /**
     * Add a cURL header containing the CSRF token from the TOKEN in our Cookie string.
     *
     * @return void
     */
    protected function create_x_csrf_token_header()
    {
        if (!empty($this->cookies) && strpos($this->cookies, 'TOKEN') !== false) {
            $cookie_bits = explode('=', $this->cookies);

            if (!array_key_exists(1, $cookie_bits)) {
                return;
            }

            $jwt_components = explode('.', $cookie_bits[1]);

            if (!array_key_exists(1, $jwt_components)) {
                return;
            }

            /** remove any existing x-csrf-token headers first */
            foreach ($this->curl_headers as $index => $header) {
                if (strpos(strtolower($header), strtolower('x-csrf-token:')) !== false) {
                    unset($this->curl_headers[$index]);
                }
            }

            $this->curl_headers[] = 'x-csrf-token: ' . json_decode(base64_decode($jwt_components[1]))->csrfToken;
        }
    }

    /**
     * Decompress a response body that is gzip-compressed without a Content-Encoding header, as delivered by the
     * Site Manager connector for a UniFi OS Server that compresses its replies. Any other body is returned as is.
     *
     * @param string $response the raw response body
     * @return string the decompressed body, or the original body when it is not a gzip stream
     */
    protected function decode_gzip_body(string $response): string
    {
        if (substr($response, 0, 2) !== "\x1f\x8b") {
            return $response;
        }

        $decoded = @gzdecode($response);

        return $decoded === false ? $response : $decoded;
    }

    /**
     * Callback function for cURL to extract and store cookies as needed.
     *
     * @param object|resource|false $ch the cURL instance (type hinting is unavailable for cURL resources)
     * @param string $header_line the response header line number
     * @return int length of the header line
     */
    protected function response_header_callback($ch, string $header_line): int
    {
        if (strpos($header_line, 'unifises') !== false || strpos($header_line, 'TOKEN') !== false) {
            $cookie = trim(str_replace(['set-cookie: ', 'Set-Cookie: '], '', $header_line));

            if (!empty($cookie)) {
                $cookie_crumbs = explode(';', $cookie);
                foreach ($cookie_crumbs as $cookie_crumb) {
                    if (strpos($cookie_crumb, 'unifises') !== false) {
                        $this->cookies            = $cookie_crumb;
                        $this->cookies_created_at = time();
                        $this->is_logged_in       = true;
                        $this->is_unifi_os        = false;
                        break;
                    }

                    if (strpos($cookie_crumb, 'TOKEN') !== false) {
                        $this->cookies            = $cookie_crumb;
                        $this->cookies_created_at = time();
                        $this->is_logged_in       = true;
                        $this->is_unifi_os        = true;
                        break;
                    }
                }
            }
        }

        return strlen($header_line);
    }

    /**
     * Execute the cURL request.
     *
     * @param string $path path for the request
     * @param object|array|null $payload optional, payload to pass with the request
     * @param bool $prefix_path optional, determines if the path should be prefixed for UniFi OS consoles
     * @return bool|string response returned by the controller API
     * @throws CurlGeneralErrorException|CurlTimeoutException|InvalidCurlMethodException|LoginFailedException|ConsoleOfflineException
     */
    protected function exec_curl(string $path, $payload = null, $prefix_path = true)
    {
        if (!in_array($this->curl_method, self::CURL_METHODS_ALLOWED)) {
            throw new InvalidCurlMethodException();
        }

        if ($this->is_site_manager_proxy) {
            $connector_base = self::SITE_MANAGER_BASE_URL
                            . '/v1/connector/consoles/' . $this->site_manager_console_id;

            if ($prefix_path) {
                $url = $connector_base . '/network' . $path;
            } else {
                $url = $connector_base . $path;
            }
        } elseif ($this->is_unifi_os && $prefix_path) {
            $url = $this->baseurl . '/proxy/network' . $path;
        } else {
            $url = $this->baseurl . $path;
        }

        $ch = $this->get_curl_handle();

        $curl_options = [
            CURLOPT_URL => $url,
        ];

        /** When a payload is passed. */
        $json_payload = '';
        if (!empty($payload)) {
            $json_payload                     = json_encode($payload, JSON_UNESCAPED_SLASHES);
            $curl_options[CURLOPT_POSTFIELDS] = $json_payload;

            /**
             * Should not use GET (the default request type) or DELETE when passing a payload,
             * switch to POST instead.
             */
            if ($this->curl_method === 'GET' || $this->curl_method === 'DELETE') {
                $this->curl_method = 'POST';
            }
        }

        switch ($this->curl_method) {
            case 'POST':
                $curl_options[CURLOPT_POST] = true;
                break;
            case 'DELETE':
                $curl_options[CURLOPT_CUSTOMREQUEST] = 'DELETE';
                break;
            case 'PUT':
                $curl_options[CURLOPT_CUSTOMREQUEST] = 'PUT';
                break;
            case 'PATCH':
                $curl_options[CURLOPT_CUSTOMREQUEST] = 'PATCH';
                break;
        }

        if (!$this->is_api_key_mode() && !$this->is_site_manager_proxy && $this->is_unifi_os && $this->curl_method !== 'GET') {
            $this->create_x_csrf_token_header();
        }

        /** Inject the appropriate API key header. Site Manager proxy takes precedence. */
        if ($this->is_site_manager_proxy) {
            foreach ($this->curl_headers as $index => $header) {
                if (stripos($header, 'x-api-key:') !== false) {
                    unset($this->curl_headers[$index]);
                }
            }

            $this->curl_headers[] = 'X-API-KEY: ' . $this->site_manager_api_key;
        } elseif ($this->is_api_key_mode()) {
            foreach ($this->curl_headers as $index => $header) {
                if (stripos($header, 'x-api-key:') !== false) {
                    unset($this->curl_headers[$index]);
                }
            }

            $this->curl_headers[] = 'X-API-KEY: ' . $this->api_key;
        }

        $curl_options[CURLOPT_HTTPHEADER] = $this->curl_headers;

        curl_setopt_array($ch, $curl_options);

        /** In proxy mode, enforce SSL verification for api.ui.com (valid public CA certificate). */
        if ($this->is_site_manager_proxy) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        }

        /** Execute the cURL request. */
        $response = curl_exec($ch);

        /** Get the HTTP response code and error number. */
        $http_code    = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error_number = curl_errno($ch);

        if ($error_number) {
            if (in_array($error_number, [CURLE_OPERATION_TIMEDOUT, CURLE_OPERATION_TIMEOUTED])) {
                throw new CurlTimeoutException(curl_error($ch), $http_code, curl_getinfo($ch));
            }

            throw new CurlGeneralErrorException('cURL error: ' . curl_error($ch), $http_code, curl_getinfo($ch));
        }

        /**
         * The Site Manager connector passes the console's body through unchanged. Some UniFi OS Servers compress
         * their JSON replies and the connector drops the Content-Encoding header, so cURL cannot decode them.
         * Decompress such gzip bodies ourselves, in proxy mode only.
         */
        if ($this->is_site_manager_proxy && is_string($response)) {
            $response = $this->decode_gzip_body($response);
        }

        /** In proxy mode, HTTP 408 means the console is offline or unreachable. */
        if ($http_code === 408 && $this->is_site_manager_proxy) {
            throw new ConsoleOfflineException(
                'Console did not respond via the Site Manager proxy (HTTP 408). The console may be offline or running firmware < 5.0.3.',
                $http_code
            );
        }

        /**
         * An HTTP response code 401 (Unauthorized) indicates the Cookie/Token has expired, in which case
         * re-login is required.
         */
        if ($http_code === 401) {
            if ($this->is_site_manager_proxy) {
                throw new LoginFailedException(
                    'Site Manager API key rejected (HTTP 401). Verify the key is valid and has access to this console.',
                    $http_code
                );
            }

            if ($this->is_api_key_mode()) {
                throw new LoginFailedException(
                    'API key rejected by the controller (HTTP 401). Verify the key is valid and has the required permissions.',
                    $http_code
                );
            }

            if ($this->debug) {
                error_log(__FUNCTION__ . ': need to re-login to UniFi controller');
            }

            if ($this->exec_retries === 0) {
                /**
                 * Explicitly clear the expired Cookie/Token, update other properties and log out before logging in
                 * again.
                 */
                if (isset($_SESSION[$this->unificookie_name])) {
                    $_SESSION[$this->unificookie_name] = '';
                }

                $this->is_logged_in       = false;
                $this->cookies            = '';
                $this->cookies_created_at = 0;
                $this->exec_retries++;

                if(PHP_VERSION_ID < 80500) {
                    curl_close($ch);
                }

                /** Re-login, and if successful, execute the same cURL request again. */
                if ($this->login()) {
                    if ($this->debug) {
                        error_log(__FUNCTION__ . ': re-logged in, calling exec_curl again');
                    }

                    return $this->exec_curl($path, $payload, $prefix_path);
                }

                throw new LoginFailedException('Cookie/Token has expired and re-login failed.', $http_code);
            }

            throw new LoginFailedException('Login failed, check the credentials.', $http_code);
        }

        if ($this->debug) {
            print PHP_EOL . '<pre>';
            print PHP_EOL . '---------cURL INFO-----------' . PHP_EOL;
            print_r(curl_getinfo($ch));
            print PHP_EOL . '-------URL & PAYLOAD---------' . PHP_EOL;
            print $url . PHP_EOL;

            if (empty($json_payload)) {
                print 'empty payload';
            }

            print $json_payload;
            print PHP_EOL . '----------RESPONSE-----------' . PHP_EOL;
            print $response;
            print PHP_EOL . '-----------------------------' . PHP_EOL;
            print '</pre>' . PHP_EOL;
        }

        if(PHP_VERSION_ID < 80500) {
            curl_close($ch);
        }

        /** Set the method back to the default value, just in case. */
        $this->curl_method = self::DEFAULT_CURL_METHOD;

        return $response;
    }

    /**
     * Create and return a new cURL handle.
     *
     * @return object|resource CurlHandle object with PHP 8.* and higher, or a resource for lower PHP versions
     */
    protected function get_curl_handle()
    {
        $ch           = curl_init();
        $curl_options = [
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HTTP_VERSION   => $this->curl_http_version,
            CURLOPT_SSL_VERIFYPEER => $this->curl_ssl_verify_peer,
            CURLOPT_SSL_VERIFYHOST => $this->curl_ssl_verify_host,
            CURLOPT_CONNECTTIMEOUT => $this->curl_connect_timeout,
            CURLOPT_TIMEOUT        => $this->curl_request_timeout,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_HEADERFUNCTION => [$this, 'response_header_callback'],
        ];

        if ($this->debug) {
            $curl_options[CURLOPT_VERBOSE] = true;
        }

        if (!empty($this->cookies)) {
            $curl_options[CURLOPT_COOKIESESSION] = true;
            $curl_options[CURLOPT_COOKIE]        = $this->cookies;
        }

        curl_setopt_array($ch, $curl_options);

        return $ch;
    }
}
