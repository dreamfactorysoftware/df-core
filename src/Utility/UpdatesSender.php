<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Models\InstanceId;
use DreamFactory\Core\Statistics\Checkin;
use DreamFactory\Core\Statistics\InstallRef;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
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

            // The receiving service stores these notices in columns that do not allow empty values (it turns an empty
            // string into NULL), so every required field is sent non-empty and within its column's length. An
            // unusable notice is answered 500 and lost.
            $data = [
                'email' => static::field($userData['email'] ?? null, 'unknown', 255),
                // The server's address is not sent: 0.0.0.0 fills the required field.
                'ip_address' => static::NO_ADDRESS,
                'install_type' => static::field(env('DF_INSTALL'), 'unknown', 50),
                'phone_number' => static::field($userData['phone'] ?? null, '', 20),
                'license_level' => static::field(Environment::getLicenseLevel(), 'unknown', 50),
                'license_key' => static::field(env('DF_LICENSE_KEY'), 'unknown', 50),
                'version' => static::field(Config::get('app.version'), 'unknown', 20),
                'server_os' => static::field(static::serverOs(), 'unknown', 255),
                'install_ref' => static::installRef(),
            ];

            $options = ['json' => $data, 'timeout' => 2, 'connect_timeout' => 2] + Checkin::certificateOptions();
            if (static::$sender !== null) {
                (static::$sender)(self::URL, $data, $options);

                return;
            }

            $client = new Client();
            $client->postAsync(self::URL, $options)->wait();
        } catch (\Throwable $e) {
            // Never stops the setup, but leaves a trace: the notice is sent only once, at the first administrator.
            Log::warning('Install notification not delivered: ' . $e->getMessage());
        }
    }

    /** Placeholder for the address field the receiving service requires. */
    public const NO_ADDRESS = '0.0.0.0';

    /**
     * A notice field as the receiving service can store it: a trimmed string cut to $max characters, or $fallback
     * when the value is missing or empty.
     */
    public static function field($value, string $fallback, int $max): string
    {
        $value = is_scalar($value) ? trim((string)$value) : '';
        if ($value === '') {
            $value = $fallback;
        }

        return mb_substr($value, 0, $max);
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
