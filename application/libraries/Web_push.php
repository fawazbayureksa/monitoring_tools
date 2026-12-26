<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Pure-PHP Web Push (VAPID RFC 8292 + aes128gcm RFC 8291) library.
 * Requires PHP OpenSSL and cURL extensions (no external Composer deps).
 */
class Web_push {

    protected $CI;
    protected $public_key;
    protected $private_pem;

    public function __construct() {
        $this->CI =& get_instance();
        $this->CI->load->database();
    }

    /**
     * Get (or lazily generate and persist) the VAPID keypair.
     */
    public function get_public_key() {
        $this->ensure_keys();
        return $this->public_key;
    }

    protected function ensure_keys() {
        if ($this->public_key && $this->private_pem) {
            return;
        }
        if (!$this->CI->db->table_exists('app_settings')) {
            return;
        }

        $pub = $this->get_setting('vapid_public_key');
        $priv = $this->get_setting('vapid_private_pem');

        if ($pub && $priv) {
            $this->public_key = $pub;
            $this->private_pem = $priv;
            return;
        }

        if (!function_exists('openssl_pkey_new')) {
            return;
        }

        $res = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$res) {
            return;
        }

        $details = openssl_pkey_get_details($res);
        $pem = '';
        openssl_pkey_export($res, $pem);

        $x = str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT);
        $y = str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT);
        $raw_pub = "\x04" . $x . $y;

        $this->public_key = $this->base64url_encode($raw_pub);
        $this->private_pem = $pem;

        $this->save_setting('vapid_public_key', $this->public_key);
        $this->save_setting('vapid_private_pem', $this->private_pem);
    }

    /**
     * Send a Web Push notification to a single subscription row.
     *
     * @param array $subscription ['endpoint', 'p256dh', 'auth_token']
     * @param array $payload      ['title', 'body', 'url', 'tag']
     * @return array ['ok' => bool, 'status' => int, 'expired' => bool, 'error' => string]
     */
    public function send($subscription, $payload) {
        $this->ensure_keys();
        if (!$this->public_key || !$this->private_pem || !function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'expired' => false, 'error' => 'WebPush prerequisites missing'];
        }

        $endpoint = isset($subscription['endpoint']) ? $subscription['endpoint'] : '';
        $p256dh   = isset($subscription['p256dh']) ? $subscription['p256dh'] : '';
        $auth     = isset($subscription['auth_token']) ? $subscription['auth_token'] : '';

        if (!$endpoint || !$p256dh || !$auth) {
            return ['ok' => false, 'status' => 0, 'expired' => false, 'error' => 'Invalid subscription'];
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $encrypted = $this->encrypt_payload($json, $p256dh, $auth);
        if (!$encrypted) {
            return ['ok' => false, 'status' => 0, 'expired' => false, 'error' => 'Encryption failed'];
        }

        $jwt = $this->create_vapid_jwt($endpoint);
        if (!$jwt) {
            return ['ok' => false, 'status' => 0, 'expired' => false, 'error' => 'VAPID JWT failed'];
        }

        $headers = [
            'Authorization: vapid t=' . $jwt . ', k=' . $this->public_key,
            'Content-Encoding: aes128gcm',
            'Content-Type: application/octet-stream',
            'TTL: 86400',
            'Urgency: high',
        ];

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $encrypted,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
        ]);

        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $expired = ($status === 404 || $status === 410);
        $ok = ($status >= 200 && $status < 300);

        return [
            'ok'      => $ok,
            'status'  => $status,
            'expired' => $expired,
            'error'   => $err,
        ];
    }

    protected function encrypt_payload($plaintext, $client_pub_b64, $auth_b64) {
        $client_pub_raw = $this->base64url_decode($client_pub_b64);
        $auth_secret    = $this->base64url_decode($auth_b64);

        if (strlen($client_pub_raw) !== 65 || strlen($auth_secret) < 16) {
            return false;
        }

        // Convert client's 65-byte uncompressed P-256 key to PEM
        $spki_prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200');
        $client_pem = "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki_prefix . $client_pub_raw), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
        $client_key = openssl_pkey_get_public($client_pem);
        if (!$client_key) {
            return false;
        }

        $ephemeral = openssl_pkey_new([
            'curve_name'       => 'prime256v1',
            'private_key_type' => OPENSSL_KEYTYPE_EC,
        ]);
        if (!$ephemeral) {
            return false;
        }

        $eph_details = openssl_pkey_get_details($ephemeral);
        $server_pub_raw = "\x04"
            . str_pad($eph_details['ec']['x'], 32, "\x00", STR_PAD_LEFT)
            . str_pad($eph_details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

        $shared_secret = openssl_pkey_derive($client_key, $ephemeral, 32);
        if ($shared_secret === false || strlen($shared_secret) !== 32) {
            return false;
        }

        $salt = random_bytes(16);
        $ikm_info = "WebPush: info\x00" . $client_pub_raw . $server_pub_raw;
        $prk = hash_hkdf('sha256', $shared_secret, 32, $ikm_info, $auth_secret);

        $cek   = hash_hkdf('sha256', $prk, 16, "Content-Encoding: aes128gcm\x00", $salt);
        $nonce = hash_hkdf('sha256', $prk, 12, "Content-Encoding: nonce\x00", $salt);

        $padded = $plaintext . "\x02";
        $tag = '';
        $ciphertext = openssl_encrypt($padded, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($ciphertext === false) {
            return false;
        }

        $header = $salt . pack('N', 4096) . chr(65) . $server_pub_raw;
        return $header . $ciphertext . $tag;
    }

    protected function create_vapid_jwt($endpoint) {
        $parts = parse_url($endpoint);
        if (empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $aud = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $aud .= ':' . $parts['port'];
        }

        $header  = $this->base64url_encode(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $payload = $this->base64url_encode(json_encode([
            'aud' => $aud,
            'exp' => time() + 43200,
            'sub' => 'mailto:monitoring-tools@unitedtractors.com',
        ]));

        $signing_input = $header . '.' . $payload;
        $priv_key = openssl_pkey_get_private($this->private_pem);
        if (!$priv_key) {
            return false;
        }

        $der_sig = '';
        if (!openssl_sign($signing_input, $der_sig, $priv_key, OPENSSL_ALGO_SHA256)) {
            return false;
        }

        $raw_sig = $this->der_to_raw_ecdsa($der_sig);
        if (!$raw_sig) {
            return false;
        }

        return $signing_input . '.' . $this->base64url_encode($raw_sig);
    }

    protected function der_to_raw_ecdsa($der) {
        $pos = 0;
        if (ord($der[$pos++]) !== 0x30) return false;
        $len = ord($der[$pos++]);
        if ($len & 0x80) {
            $pos += ($len & 0x7f);
        }
        if (ord($der[$pos++]) !== 0x02) return false;
        $r_len = ord($der[$pos++]);
        $r = substr($der, $pos, $r_len);
        $pos += $r_len;

        if (ord($der[$pos++]) !== 0x02) return false;
        $s_len = ord($der[$pos++]);
        $s = substr($der, $pos, $s_len);

        $r = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT);
        $s = str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);

        return substr($r, -32) . substr($s, -32);
    }

    protected function get_setting($key) {
        $row = $this->CI->db->get_where('app_settings', ['setting_key' => $key])->row_array();
        return $row ? $row['setting_value'] : null;
    }

    protected function save_setting($key, $value) {
        $exists = $this->CI->db->get_where('app_settings', ['setting_key' => $key])->row_array();
        if ($exists) {
            $this->CI->db->where('setting_key', $key)->update('app_settings', ['setting_value' => $value]);
        } else {
            $this->CI->db->insert('app_settings', ['setting_key' => $key, 'setting_value' => $value]);
        }
    }

    protected function base64url_encode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    protected function base64url_decode($data) {
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($data, '-_', '+/'));
    }
}
