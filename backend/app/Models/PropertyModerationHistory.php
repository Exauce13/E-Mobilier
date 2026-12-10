<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyModerationHistory extends Model
{
    use HasFactory;

    protected $table = 'property_moderation_histories';

    protected $fillable = [
        'propriete_id',
        'actor_id',
        'actor_role',
        'action',
        'previous_status',
        'new_status',
        'motif',
    ];

    public function propriete(): BelongsTo
    {
        return $this->belongsTo(Proprietes::class, 'propriete_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
