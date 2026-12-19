<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Notifications extends CI_Controller {

    public function __construct() {
        parent::__construct();
        $this->load->model('M_Requests');
        $this->load->model('M_Notifications');
        $this->load->library('web_push');
    }

    /**
     * Return VAPID public key for browser PushManager.subscribe().
     */
    public function vapid_key() {
        $this->output->set_content_type('application/json');
        if (!$this->session->userdata('logged_in')) {
            $this->output->set_status_header(401);
            echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
            return;
        }

        echo json_encode([
            'ok'         => true,
            'public_key' => $this->web_push->get_public_key(),
        ]);
    }

    /**
     * Save or update the current user's Web Push subscription.
     */
    public function subscribe() {
        $this->output->set_content_type('application/json');
        if (!$this->session->userdata('logged_in')) {
            $this->output->set_status_header(401);
            echo json_encode(['ok' => false, 'error' => 'Unauthorized']);
            return;
        }

        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);
        if (!is_array($body) || empty($body['endpoint']) || empty($body['keys']['p256dh']) || empty($body['keys']['auth'])) {
            $this->output->set_status_header(400);
            echo json_encode(['ok' => false, 'error' => 'Invalid subscription payload']);
            return;
        }

        $saved = $this->M_Notifications->save_subscription(
            $this->session->userdata('user_id'),
            $this->session->userdata('role'),
            $body['endpoint'],
            $body['keys']['p256dh'],
            $body['keys']['auth'],
            $this->input->user_agent()
        );

        echo json_encode(['ok' => (bool) $saved]);
    }

    /**
     * Deactivate the current user's Web Push subscription for this device.
     */
    public function unsubscribe() {
        $this->output->set_content_type('application/json');
        if (!$this->session->userdata('logged_in')) {
            echo json_encode(['ok' => true]);
            return;
        }

        $raw = file_get_contents('php://input');
        $body = json_decode($raw, true);
        $endpoint = (is_array($body) && !empty($body['endpoint'])) ? $body['endpoint'] : null;

        $this->M_Notifications->deactivate_subscription($this->session->userdata('user_id'), $endpoint);
        echo json_encode(['ok' => true]);
    }

    /**
     * Poll pending notifications for the logged-in user (used by background JS poller & live bell badge).
     */
    public function poll() {
        $this->output->set_content_type('application/json');
        if (!$this->session->userdata('logged_in')) {
            $this->output->set_status_header(401);
            echo json_encode(['ok' => false, 'authenticated' => false, 'count' => 0, 'data' => []]);
            return;
        }

        $result = $this->M_Requests->get_notifications();
        echo json_encode([
            'ok'            => true,
            'authenticated' => true,
            'role'          => $this->session->userdata('role'),
            'user_id'       => (int) $this->session->userdata('user_id'),
            'count'         => isset($result['count']) ? (int) $result['count'] : 0,
            'data'          => isset($result['data']) ? $result['data'] : [],
        ]);
    }

    /**
     * CLI-only test script to send a Web Push notification to a user (default: 'admin').
     * Usage: php index.php notifications test_push admin
     */
    public function test_push($target = 'admin') {
        if (!is_cli()) {
            show_404();
            return;
        }

        $user = $this->db->group_start()
            ->where('nrp', $target)
            ->or_where('username', $target)
            ->group_end()
            ->get('users')
            ->row_array();

        if (!$user) {
            echo "User '{$target}' not found." . PHP_EOL;
            return;
        }

        $subs = $this->db->get_where('push_subscriptions', [
            'user_id'   => (int) $user['id'],
            'is_active' => 1,
        ])->result_array();

        if (empty($subs)) {
            echo "No active push subscriptions found for '{$target}' (user_id={$user['id']}). Log in as '{$target}' and enable notifications first." . PHP_EOL;
            return;
        }

        $payload = [
            'title' => 'Test Notification (' . strtoupper($user['role']) . ')',
            'body'  => 'Halo ' . $user['name'] . ', ini test Web Push notification ke device Anda.',
            'url'   => site_url('dashboard'),
            'tag'   => 'test-push-' . time(),
        ];

        foreach ($subs as $sub) {
            $res = $this->web_push->send($sub, $payload);
            echo "Subscription #{$sub['id']} -> ok=" . ($res['ok'] ? 'true' : 'false')
                . ", status={$res['status']}"
                . (!empty($res['error']) ? ", error={$res['error']}" : '')
                . PHP_EOL;
            if (!empty($res['expired'])) {
                $this->db->where('id', $sub['id'])->delete('push_subscriptions');
                echo "Removed expired subscription #{$sub['id']}" . PHP_EOL;
            }
        }
    }
}
