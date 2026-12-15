<div class="space-y-4 text-sm">
    <dl class="grid grid-cols-2 gap-x-6 gap-y-2 rounded-xl bg-gray-50 p-4 dark:bg-gray-900">
        <dt>Reported vendor / model</dt><dd>{{ $details['vendor'] }} / {{ $details['model'] }}</dd>
        <dt>Firmware</dt><dd>{{ $details['firmware'] }}</dd>
        <dt>Connector status</dt><dd>{{ ucfirst($details['status']) }}</dd>
        <dt>Isolation response</dt><dd>{{ $details['response'] ?? 'No confirmed response' }}</dd>
    </dl>
    @if ($restore)
        <p>This requests a fresh status check, then a connector-specific return to service. A separate charger confirmation is required. It does not send a remote start.</p>
    @else
        <p>This checks the charger, then requests that only this connector be made unavailable. It does not restart the charger or unlock the cable.</p>
        <p>The unused hold is released only after an Accepted response and fresh Unavailable status, with no transaction or meter evidence. Some firmware schedules this change until unplugging; in that case the session and funds remain pending.</p>
        <p class="font-medium">After recovery, use Return connector to service as a separate confirmed step.</p>
    @endif
</div>
