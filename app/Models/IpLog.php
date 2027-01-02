<?php

declare(strict_types=1);

/**
 * @property int $id
 * @property string $ip
 * @property int $userid
 * @property string|null $access
 * @property string|null $uri
 * @property int $count
 */

namespace App\Models;

use App\Support\Cast;
use App\Support\Network;
use Illuminate\Database\Eloquent\Casts\Attribute;

class IpLog extends NexusModel
{
    /** @var string */
    protected $table = 'iplog';

    /** @var list<string> */
    protected $fillable = ['ip', 'userid', 'access', 'uri', 'count'];

    /** @var array<string, string> */
    protected $casts = [
        'access' => 'datetime',
    ];

    /** @return  Attribute<mixed, mixed> */
    protected function ipLocation(): Attribute
    {
        return new Attribute(
            get: fn (mixed $value, array $attributes) => $this->getIpLocation(Cast::toStr($attributes['ip'] ?? ''))
        );
    }

    /**
     * @return mixed
     */
    private function getIpLocation(string $ip)
    {
        $result = Network::geoIpInfo($ip) ?: [];
        $out = Cast::toStr($result['name'] ?? '');
        $suffix = [];
        if (! empty($result['city_en'])) {
            $suffix[] = Cast::toStr($result['city_en']);
        }
        if (! empty($result['country_en'])) {
            $suffix[] = Cast::toStr($result['country_en']);
        }
        if (! empty($result['continent_en'])) {
            $suffix[] = Cast::toStr($result['continent_en']);
        }
        if (! empty($suffix)) {
            $out .= ' '.implode(', ', $suffix);
        }

        return $out;
    }
}
