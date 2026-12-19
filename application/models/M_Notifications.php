<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class M_Notifications extends CI_Model {

    public function __construct() {
        parent::__construct();
        $this->load->database();
    }

    /**
     * Save or reactivate a browser push subscription for the logged-in user.
     */
    public function save_subscription($user_id, $role, $endpoint, $p256dh, $auth_token, $user_agent = '') {
        if (!$this->db->table_exists('push_subscriptions')) {
            return false;
        }

        $endpoint_hash = hash('sha256', $endpoint);

        // Deactivate same endpoint for any other user on this device so only the logged-in user receives pushes
        $this->db->where('endpoint_hash', $endpoint_hash);
        $this->db->where('user_id !=', (int) $user_id);
        $this->db->update('push_subscriptions', ['is_active' => 0]);

        $existing = $this->db->get_where('push_subscriptions', [
            'user_id'       => (int) $user_id,
            'endpoint_hash' => $endpoint_hash,
        ])->row_array();

        $data = [
            'user_id'       => (int) $user_id,
            'role'          => (string) $role,
            'endpoint'      => (string) $endpoint,
            'endpoint_hash' => $endpoint_hash,
            'p256dh'        => (string) $p256dh,
            'auth_token'    => (string) $auth_token,
            'user_agent'    => substr((string) $user_agent, 0, 255),
            'is_active'     => 1,
        ];

        if ($existing) {
            $this->db->where('id', $existing['id']);
            return $this->db->update('push_subscriptions', $data);
        }

        return $this->db->insert('push_subscriptions', $data);
    }

    /**
     * Deactivate a subscription (e.g. on logout or explicit unsubscribe).
     */
    public function deactivate_subscription($user_id, $endpoint = null) {
        if (!$this->db->table_exists('push_subscriptions')) {
            return false;
        }
        $this->db->where('user_id', (int) $user_id);
        if ($endpoint) {
            $this->db->where('endpoint_hash', hash('sha256', $endpoint));
        }
        return $this->db->update('push_subscriptions', ['is_active' => 0]);
    }

    /**
     * Dispatch Web Push notifications to all active devices matching target roles or specific user/NRP.
     *
     * @param array $roles       e.g. ['supervisor', 'spv', 'master']
     * @param array $payload     ['title', 'body', 'url', 'tag']
     * @param array $target_user optional ['user_id' => int, 'nrp' => string]
     */
    public function push_to_targets($roles, $payload, $target_user = []) {
        if (!$this->db->table_exists('push_subscriptions')) {
            return;
        }

        $this->db->select('ps.*');
        $this->db->from('push_subscriptions ps');
        $this->db->join('users u', 'u.id = ps.user_id', 'inner');
        $this->db->where('ps.is_active', 1);

        $this->db->group_start();
        $has_filter = false;
        if (!empty($roles)) {
            $this->db->where_in('u.role', $roles);
            $has_filter = true;
        }
        if (!empty($target_user['user_id'])) {
            if ($has_filter) {
                $this->db->or_where('u.id', (int) $target_user['user_id']);
            } else {
                $this->db->where('u.id', (int) $target_user['user_id']);
            }
            $has_filter = true;
        }
        if (!empty($target_user['nrp'])) {
            if ($has_filter) {
                $this->db->or_where('u.nrp', $target_user['nrp']);
            } else {
                $this->db->where('u.nrp', $target_user['nrp']);
            }
            $has_filter = true;
        }
        $this->db->group_end();

        if (!$has_filter) {
            return;
        }

        $subs = $this->db->get()->result_array();
        if (empty($subs)) {
            return;
        }

        $this->load->library('web_push');

        foreach ($subs as $sub) {
            $res = $this->web_push->send($sub, $payload);
            if (!empty($res['expired'])) {
                $this->db->where('id', $sub['id'])->delete('push_subscriptions');
            }
        }
    }
}
