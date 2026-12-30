<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Models\InstanceId;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\InstallRef;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Config;
use DreamFactory\Core\Utility\Environment;

class UpdatesSender
{
    public const URL = 'https://updates.dreamfactory.com/api/fresh-instances';

    /** Test hook: called with (url, data, options) instead of sending the install notification. */
    public static ?\Closure $sender = null;

    public static function sendFreshInstanceData($userData, $skipAuthCheck = false)
    {
        try {
            if (!$skipAuthCheck && !Session::isAuthenticated()) {
                return;
            }

            $data = [
                'email' => $userData['email'] ?? '',
                // Sent empty: the field is kept because the receiving service still expects it.
                'ip_address' => '',
                'install_type' => env('DF_INSTALL', 'unknown'),
                'phone_number' => $userData['phone'] ?? '',
                'license_level' => Environment::getLicenseLevel(),
                'license_key' => env('DF_LICENSE_KEY', 'unknown'),
                'version' => Config::get('app.version'),
                'server_os' => static::serverOs(),
                'install_ref' => static::installRef(),
            ];

            $options = ['json' => $data, 'timeout' => 2, 'connect_timeout' => 2] + Checkin::certificateOptions();
            if (static::$sender !== null) {
                (static::$sender)(self::URL, $data, $options);

                return;
            }

            $client = new Client();
            $promise = $client->postAsync(self::URL, $options);

            $promise->wait();

        } catch (\Throwable $e) {
            // Fail silently
        }
    }

    /** Operating system name, release, version and machine type (php_uname() without the host name). */
    public static function serverOs(): string
    {
        $parts = [];
        foreach (['s', 'r', 'v', 'm'] as $mode) {
            $parts[] = php_uname($mode);
        }

        return strtolower(trim(implode(' ', $parts)));
    }

    /**
     * The registration reference (see DreamFactory\Core\Statistics\InstallRef), null when DF_STATS_LINK=false or
     * when the instance id cannot be read. The instance id is only read here, never created.
     */
    public static function installRef(): ?string
    {
        try {
            if (!InstallRef::enabled()) {
                return null;
            }

            return InstallRef::of(InstanceId::query()->orderBy('id')->value('instance_id'));
        } catch (\Throwable $e) {
            return null;
        }
    }
}
