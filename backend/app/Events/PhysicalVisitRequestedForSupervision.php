<?php

namespace App\Events;

use App\Models\Visite_client;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PhysicalVisitRequestedForSupervision
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Visite_client $visite
    ) {
    }
}
