<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ChannelCostSupplier extends Model
{
    protected $connection = 'alerts';

    protected $fillable = ['name', 'prefix', 'included_ids', 'excluded_ids'];

    protected $casts = [
        'included_ids' => 'array',
        'excluded_ids' => 'array',
        'mappings' => 'array',
    ];

    protected $hidden = ['mappings'];

    public function channelIds(array $channels): array
    {
        $ids = [];
        foreach ($channels as $channel) {
            $id = $channel['id'];
            if ($channel['deleted'] || in_array($id, $this->excluded_ids, true)) {
                continue;
            }
            if (in_array($id, $this->included_ids, true) || Str::startsWith(Str::lower($channel['name']), $this->prefix)) {
                $ids[] = $id;
            }
        }

        return $ids;
    }
}
