<?php

namespace App\Listeners;

use App\Events\PhysicalVisitRequestedForSupervision;
use App\Events\PropertySubmittedForSupervision;
use App\Events\SearchRequestSubmittedForSupervision;
use App\Services\SuperAdminSupervisionNotificationService;

class NotifySuperAdminsOfPlatformActivity
{
    public function __construct(
        protected SuperAdminSupervisionNotificationService $supervisionNotifications
    ) {
    }

    public function handlePublication(PropertySubmittedForSupervision $event): void
    {
        $this->supervisionNotifications->notifyNewPublication($event->propriete);
    }

    public function handleVisit(PhysicalVisitRequestedForSupervision $event): void
    {
        $this->supervisionNotifications->notifyNewVisitRequest($event->visite);
    }

    public function handleSearchRequest(SearchRequestSubmittedForSupervision $event): void
    {
        $this->supervisionNotifications->notifyNewSearchRequest($event->demande);
    }
}
