<div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
    <h2 class="font-semibold">Billing</h2>
    <p class="text-xs text-muted-foreground">Who is invoiced for this client's care. Contacts come from Finance.</p>
    <form method="POST" action="{{ route('home-care.clients.billing', $client->uuid) }}" class="grid gap-2 text-sm md:grid-cols-3">
        @csrf
        <select name="contact_id" class="kt-input"><option value="">No billing contact</option>@foreach($billing['contacts'] as $contact)<option value="{{ $contact->id }}" @selected($billing['current']?->contact_id === $contact->id)>{{ $contact->name }}</option>@endforeach</select>
        <input name="reference" class="kt-input" value="{{ $billing['current']?->reference }}" placeholder="Reference, for example an authorisation number">
        <button class="kt-btn kt-btn-outline" type="submit">Save billing contact</button>
    </form>
    @if($billing['contacts']->isEmpty())<p class="text-xs text-muted-foreground">No Finance contacts yet. Add one in Finance first.</p>@endif
</div></div>
