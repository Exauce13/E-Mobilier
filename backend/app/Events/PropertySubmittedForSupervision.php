<?php

namespace App\Events;

use App\Models\Proprietes;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PropertySubmittedForSupervision
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Proprietes $propriete
    ) {
    }
}
