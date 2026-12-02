<?php

namespace App\Events;

use App\Models\Demande_client;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SearchRequestSubmittedForSupervision
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Demande_client $demande
    ) {
    }
}
