<div class="space-y-4 text-sm">
    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 rounded-xl bg-gray-50 p-4 dark:bg-gray-900">
        <dt>Reported vendor / model</dt><dd>{{ $details['vendor'] }} / {{ $details['model'] }}</dd>
        <dt>Firmware</dt><dd>{{ $details['firmware'] }}</dd>
        <dt>Connector status</dt><dd>{{ ucfirst($details['status']) }}</dd>
        <dt>Isolation response</dt><dd>{{ $details['response'] ?? 'No confirmed response' }}</dd>
    </dl>
    @if ($restore)
        <p>First confirm the EV is disconnected and no power is flowing. This requests fresh status, then a connector-specific return to service. Accepted plus fresh Available is required. Preparing does not clear the recovery fence.</p>
        <p>Isolation does not prove the firmware has forgotten its earlier start request. Returning a still-plugged EV could restart that request. This action never sends a remote start.</p>
        <p>A scheduled or uncertain isolation can be backed out after its deadline buffer and confirmed EV disconnection. This keeps the unused hold pending until the charger reports Available; it does not force settlement.</p>
    @else
        <p>This checks the charger, then requests that only this connector be made unavailable. It does not restart the charger or unlock the cable.</p>
        <p>The unused hold is released only after an Accepted response and fresh Unavailable status, with no transaction or meter evidence. Some firmware schedules this change until unplugging; in that case the session and funds remain pending.</p>
        <p class="font-medium">After recovery, use Return connector to service as a separate confirmed step.</p>
    @endif
</div>
