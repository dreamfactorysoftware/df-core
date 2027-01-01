<?php

namespace DreamFactory\Core\Components;

use DreamFactory\Core\Models\InstanceId;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\UpdatesSender as Sender;
use Exception;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;


/**
 * Class UpdatesSender
 *
 */

class UpdatesSender {

    /**
     * @param $service_type
     *
     */
    public static function sendServiceData(string $service_type) {
        $updates_endpoint = 'https://updates.dreamfactory.com/api/created-services';

        // Never fails the service creation: a session without a user (API key) or any send problem is logged only.
        try {
            if (!Session::isAuthenticated()) {
                return;
            }
            $data = UpdatesSender::gatherServiceAnalyticData($service_type);
            if (static::$sender !== null) {
                (static::$sender)($updates_endpoint, $data);

                return;
            }
            $client = new \GuzzleHttp\Client();
            $client->postAsync($updates_endpoint, [
                'json' => $data,
                'timeout' => 2,
                'connect_timeout' => 2
            ])
                ->then(
                    function (ResponseInterface $_ignore) {},
                    function (Exception $ex) {
                        \Log::warning('Created-services notice not delivered: ' . $ex->getMessage());
                    }
                )
                ->wait();
        } catch (\Throwable $e) {
            \Log::warning('Created-services notice not delivered: ' . $e->getMessage());
        }
    }

    /** Test hook: called with (url, data) instead of sending the notice. */
    public static ?\Closure $sender = null;

    /**
     * @param $service_type
     *
     * @return array
     */
    public static function gatherServiceAnalyticData(string $service_type) {
        $instance_id = InstanceId::getInstanceIdOrGenerate();
        $user = Session::user();

        // Every field is required by the receiving service (see Utility\UpdatesSender::field()).
        $data = [];
        $data['service_type'] = Sender::field($service_type, 'unknown', 255);
        $data['instance_id'] = Sender::field($instance_id, 'unknown', 255);
        // The server's address is not sent: 0.0.0.0 fills the required field.
        $data['ip_address'] = Sender::NO_ADDRESS;
        $data['email'] = Sender::field($user ? $user->getAttribute('email') : null, 'unknown', 255);

        return $data;
    }
}
