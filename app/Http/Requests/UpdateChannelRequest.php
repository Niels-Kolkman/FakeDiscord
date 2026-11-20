<?php

namespace App\Http\Requests;

use App\Models\Channel;

/**
 * Rename a channel, change its topic or move it to another category.
 */
class UpdateChannelRequest extends StoreChannelRequest
{
    /**
     * Manage Channels, and the channel must be one the member can see:
     * a hidden channel's settings are closed too.
     */
    public function authorize(): bool
    {
        return parent::authorize() && ($this->user()?->can('view', $this->channel()) ?? false);
    }

    public function channel(): Channel
    {
        $channel = $this->route('channel');
        abort_unless($channel instanceof Channel, 404);

        return $channel;
    }
}
