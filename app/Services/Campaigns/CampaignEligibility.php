<?php

namespace App\Services\Campaigns;

use App\Models\Contact;
use App\Models\FlowExecution;

class CampaignEligibility
{
    public function hasValidDestination(Contact $contact): bool
    {
        return $contact->whatsAppAddress() !== null;
    }

    public function canSend(FlowExecution $execution): bool
    {
        // Descendants retain campaign origin in their context through flow jumps.
        if (! $execution->campaign_lead_id && $execution->trigger_source !== 'campaign' && ! ($execution->context['campaign_origin'] ?? false)) {
            return true;
        }
        $contact = Contact::where('workspace_id', $execution->workspace_id)->find($execution->contact_id);

        return $contact && $this->hasValidDestination($contact);
    }
}
