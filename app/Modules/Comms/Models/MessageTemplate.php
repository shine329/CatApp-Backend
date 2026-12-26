<?php

declare(strict_types=1);

namespace App\Modules\Comms\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 * @property string $channel customer | partner | any
 * @property string $body
 */
class MessageTemplate extends Model
{
    use HasUlids;

    protected $table = 'message_templates';

    protected $guarded = ['id'];

    /** @return array{id: string, name: string, channel: string, body: string} */
    public function toConsole(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'channel' => $this->channel, 'body' => $this->body];
    }
}
