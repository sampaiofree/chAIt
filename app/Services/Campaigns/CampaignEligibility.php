<?php

namespace App\Services\Campaigns;

use App\Models\Contact;
use App\Models\FlowExecution;

class CampaignEligibility
{
    public function authorized(Contact $contact): bool
    {
        return $contact->campaign_authorized_at !== null && filled($contact->campaign_authorization_source) && $contact->campaign_opted_out_at === null && $contact->whatsAppAddress() !== null;
    }

    public function canSend(FlowExecution $execution): bool
    {
        // Descendants retain campaign origin in their context through flow jumps.
        if (! $execution->campaign_lead_id && $execution->trigger_source !== 'campaign' && ! ($execution->context['campaign_origin'] ?? false)) {
            return true;
        }
        $contact = Contact::where('workspace_id', $execution->workspace_id)->find($execution->contact_id);

        return $contact && $this->authorized($contact);
    }
}
