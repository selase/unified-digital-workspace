@extends('layouts.metronic.app')

@section('title', 'My visits')

@section('content')
<div class="flex flex-col gap-4" x-data="caregiverApp(@js($initial))" x-init="init()">
    <div class="flex flex-wrap items-end justify-between gap-2">
        <div><h1 class="text-xl font-bold text-foreground">My visits</h1><p class="text-xs text-muted-foreground">{{ $caregiverName }}. Your visits for today and the next week.</p></div>
        <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.my.history') }}">History</a>
    </div>

    <div class="rounded-lg p-3 text-sm" :class="online ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700'" x-text="online ? 'Online' : 'Offline: what you record is saved on this phone and sent when you are back online'"></div>
    <div class="rounded-lg bg-red-50 p-3 text-sm text-red-700" x-show="message" x-text="message" x-cloak></div>

    <div class="rounded-lg bg-muted/30 p-3 text-sm flex items-center justify-between gap-3" x-show.important="queue.length" x-cloak>
        <span><span x-text="queue.length"></span> waiting to send</span>
        <button type="button" class="kt-btn kt-btn-sm kt-btn-outline" @click="sync()" :disabled="syncing || !online">Send now</button>
    </div>

    <template x-for="problem in problems" :key="problem.id">
        <div class="rounded-lg bg-red-50 p-3 text-sm text-red-700 flex items-start justify-between gap-3">
            <span><strong x-text="problem.what"></strong>: <span x-text="problem.message"></span></span>
            <button type="button" class="text-xs underline" @click="dismiss(problem.id)">Dismiss</button>
        </div>
    </template>

    <div class="grid gap-4 lg:grid-cols-2">
        <div class="flex flex-col gap-2">
            <template x-for="visit in visits" :key="visit.uuid">
                <button type="button" class="rounded-lg bg-muted/30 p-3 text-left text-sm hover:bg-muted/50" :class="selected === visit.uuid ? 'ring-2 ring-primary' : ''" @click="select(visit.uuid)">
                    <div class="flex items-center justify-between gap-2"><strong x-text="visit.date_label + ' · ' + visit.time_label"></strong><span class="text-xs" x-text="stateLabel(visit.state)"></span></div>
                    <div><span x-text="visit.client"></span> · <span class="text-muted-foreground" x-text="visit.type"></span><span class="text-muted-foreground" x-show="visit.area" x-text="' · ' + visit.area"></span></div>
                </button>
            </template>
            <p class="rounded-lg bg-muted/30 p-3 text-sm text-muted-foreground" x-show="!visits.length" x-cloak>No visits for you in the next week.</p>
        </div>

        <div class="kt-card" x-show.important="current" x-cloak><div class="kt-card-content flex flex-col gap-3 text-sm">
            <template x-if="current">
                <div class="flex flex-col gap-3">
                    <div><h2 class="font-semibold" x-text="current.client + ' · ' + current.type"></h2><div class="text-muted-foreground" x-text="current.date_label + ', ' + current.time_label + (current.area ? ' · ' + current.area : '')"></div></div>
                    <div x-show="current.directions"><strong>Directions:</strong> <span x-text="current.directions"></span></div>
                    <div x-show="current.hazards.length" class="text-amber-700"><strong>Please note:</strong> <span x-text="current.hazards.join(', ')"></span></div>

                    @if($access !== null && $access !== '')
                        <div class="rounded-lg bg-amber-50 p-3 text-amber-900" x-show="selected === '{{ $initial['selected'] }}'"><strong>Door and access details:</strong> {{ $access }}</div>
                    @else
                        <div class="text-xs text-muted-foreground">Door and access details show while you are online, from two hours before the visit. <a class="underline" :href="visitUrl(current.uuid)">Open them now</a></div>
                    @endif

                    <div class="flex flex-wrap gap-2" x-show.important="current.state === 'upcoming' || current.state === 'due'">
                        <button type="button" class="kt-btn kt-btn-primary" @click="checkIn(current)">Check in</button>
                        <button type="button" class="kt-btn kt-btn-outline" @click="showUnable = !showUnable">Unable to complete</button>
                    </div>
                    <div class="flex flex-col gap-2" x-show.important="showUnable" x-cloak>
                        <select class="kt-input" x-model="unable.reason"><option value="">Why?</option><template x-for="(label, key) in reasons" :key="key"><option :value="key" x-text="label"></option></template></select>
                        <button type="button" class="kt-btn kt-btn-outline" :disabled="!unable.reason" @click="notDelivered(current)">Send to the office</button>
                    </div>

                    <div x-show="current.tasks.length && (current.state === 'in_progress' || current.state === 'done')">
                        <h3 class="mb-1 font-semibold">Tasks</h3>
                        <template x-for="task in current.tasks" :key="task.uuid">
                            <label class="flex items-start gap-2 rounded-lg bg-muted/30 p-2 mb-1"><input type="checkbox" class="mt-1" :checked="task.done" :disabled="current.state === 'done'" @change="tick(current, task, $event.target.checked)">
                                <span><span x-text="task.title"></span><span class="block text-xs text-muted-foreground" x-show="task.instructions" x-text="task.instructions"></span></span></label>
                        </template>
                    </div>

                    <div x-show="current.state === 'in_progress'"><button type="button" class="kt-btn kt-btn-primary" @click="checkOut(current)">Check out</button></div>
                    <div class="rounded-lg bg-green-50 p-3 text-green-700" x-show="current.state === 'done'">Visit complete. Thank you.</div>
                    <div class="rounded-lg bg-muted/30 p-3" x-show="current.state === 'not_delivered'">Sent to the office as not delivered.</div>

                    <div class="flex flex-col gap-2">
                        <textarea rows="2" class="kt-input" placeholder="Note about this visit" x-model="noteText"></textarea>
                        <button type="button" class="kt-btn kt-btn-outline" @click="saveNote(current)">Save note</button>
                    </div>

                    <div class="flex flex-col gap-2">
                        <button type="button" class="kt-btn kt-btn-outline" @click="showIncident = !showIncident">Report an incident</button>
                        <div class="flex flex-col gap-2" x-show.important="showIncident" x-cloak>
                            <select class="kt-input" x-model="incident.kind"><option value="">What happened?</option><template x-for="(label, key) in incidentKinds" :key="key"><option :value="key" x-text="label"></option></template></select>
                            <textarea rows="2" class="kt-input" placeholder="Describe what happened" x-model="incident.note"></textarea>
                            <button type="button" class="kt-btn kt-btn-primary" :disabled="!incident.kind || !incident.note.trim()" @click="reportIncident(current)">Send to the office now</button>
                        </div>
                    </div>
                </div>
            </template>
        </div></div>
    </div>

    <div class="flex items-center justify-between text-xs text-muted-foreground">
        <span x-show="locationMode !== 'off'" x-cloak>Your location is read once when you check in and once when you check out. It is never tracked in between.</span>
        <button type="button" class="underline" @click="clearPhone()">Clear this phone</button>
    </div>
</div>

<script>
    function caregiverApp(initial) {
        const KEY = 'udw-hc-' + initial.user;
        return {
            online: navigator.onLine, syncing: false, message: '', visits: initial.visits || [], selected: initial.selected, queue: [], problems: [],
            locationMode: initial.location_mode, reasons: initial.not_delivered_reasons, incidentKinds: initial.incident_kinds,
            showUnable: false, unable: { reason: '' }, showIncident: false, incident: { kind: '', note: '' }, noteText: '',
            get current() { return this.visits.find(v => v.uuid === this.selected) || null; },
            init() {
                let stored = {};
                try { stored = JSON.parse(localStorage.getItem(KEY + '-state') || '{}'); } catch (e) { stored = {}; }
                this.queue = stored.queue || []; this.problems = stored.problems || [];
                const embedded = Date.parse(initial.generated_at) || 0;
                if (stored.visits && (stored.generated_at || 0) > embedded && !this.online) { this.visits = stored.visits; }
                else if (this.queue.length) { this.visits = this.visits.map(v => this.queue.filter(e => e.visit === v.uuid).reduce((card, e) => this.local(card, e), v)); }
                if (this.selected === null && this.visits.length) { this.selected = (this.visits.find(v => v.state === 'in_progress') || this.visits.find(v => v.state === 'due') || this.visits[0]).uuid; }
                this.noteText = this.current ? (this.current.note || '') : '';
                this.persist(embedded);
                window.addEventListener('online', () => { this.online = true; this.sync(); });
                window.addEventListener('offline', () => { this.online = false; });
                if ('serviceWorker' in navigator) { navigator.serviceWorker.register(initial.urls.sw, { scope: '/home-care/my-visits' }).catch(() => {}); }
                if (this.online && this.queue.length) { this.sync(); }
            },
            persist(generatedAt) {
                const state = { queue: this.queue, problems: this.problems, visits: this.visits, generated_at: generatedAt || Date.now() };
                try { localStorage.setItem(KEY + '-state', JSON.stringify(state)); } catch (e) {}
            },
            stateLabel(state) { return { upcoming: 'Upcoming', due: 'Due now', in_progress: 'In progress', done: 'Done', not_delivered: 'Not delivered' }[state] || state; },
            visitUrl(uuid) { return initial.urls.visit + '/' + uuid; },
            select(uuid) { this.selected = uuid; this.showUnable = false; this.showIncident = false; this.noteText = this.current ? (this.current.note || '') : ''; },
            position() {
                if (this.locationMode === 'off' || !navigator.geolocation) { return Promise.resolve({}); }
                return new Promise((resolve) => navigator.geolocation.getCurrentPosition(
                    (p) => resolve({ lat: p.coords.latitude, lng: p.coords.longitude, accuracy: Math.round(p.coords.accuracy) }),
                    () => resolve({}), { enableHighAccuracy: true, timeout: 6000, maximumAge: 30000 }));
            },
            uuid() { return (crypto.randomUUID ? crypto.randomUUID() : String(Date.now()) + Math.random().toString(16).slice(2)); },
            local(card, e) {
                const c = JSON.parse(JSON.stringify(card));
                if (e.kind === 'check_in') { c.state = 'in_progress'; c.checked_in_at = e.occurred_at; }
                if (e.kind === 'check_out') { c.state = 'done'; c.checked_out_at = e.occurred_at; }
                if (e.kind === 'not_delivered') { c.state = 'not_delivered'; }
                if (e.kind === 'task') { c.tasks.forEach(t => { if (t.uuid === e.payload.task) { t.done = e.payload.done; } }); }
                if (e.kind === 'note') { c.note = e.payload.note; }
                if (e.kind === 'incident') { c.incidents = (c.incidents || 0) + 1; }
                return c;
            },
            enqueue(card, kind, payload) {
                const e = { id: this.uuid(), visit: card.uuid, kind, occurred_at: new Date().toISOString(), payload, offline: !this.online, what: card.client + ' ' + card.time_label + ' (' + kind.replace('_', ' ') + ')' };
                this.queue.push(e);
                this.visits = this.visits.map(v => v.uuid === card.uuid ? this.local(v, e) : v);
                this.persist();
                if (this.online) { this.sync(); }
            },
            async checkIn(card) { this.enqueue(card, 'check_in', await this.position()); },
            async checkOut(card) { this.enqueue(card, 'check_out', await this.position()); },
            tick(card, task, done) { this.enqueue(card, 'task', { task: task.uuid, done }); },
            saveNote(card) { this.enqueue(card, 'note', { note: this.noteText }); },
            notDelivered(card) { this.enqueue(card, 'not_delivered', { reason: this.unable.reason }); this.showUnable = false; },
            reportIncident(card) { this.enqueue(card, 'incident', { kind: this.incident.kind, note: this.incident.note }); this.incident = { kind: '', note: '' }; this.showIncident = false; },
            dismiss(id) { this.problems = this.problems.filter(p => p.id !== id); this.persist(); },
            async sync() {
                if (this.syncing || !this.queue.length) { return; }
                this.syncing = true; this.message = '';
                const sending = this.queue.slice();
                try {
                    const tokenResponse = await fetch(initial.urls.token, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
                    if (!tokenResponse.ok) { throw new Error('Please sign in again, then press Send now. What you recorded is safe on this phone.'); }
                    const { token } = await tokenResponse.json();
                    const response = await fetch(initial.urls.sync, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
                        body: JSON.stringify({ events: sending.map(({ id, visit, kind, occurred_at, payload, offline }) => ({ id, visit, kind, occurred_at, payload, offline })) }) });
                    if (!response.ok) { throw new Error('Could not send yet. What you recorded is safe on this phone.'); }
                    const data = await response.json();
                    const byId = {}; data.results.forEach(r => { byId[r.id] = r; });
                    sending.forEach(e => { const r = byId[e.id]; if (r && !r.ok) { this.problems.push({ id: e.id, what: e.what, message: r.message }); } });
                    const done = new Set(sending.map(e => e.id));
                    this.queue = this.queue.filter(e => !done.has(e.id));
                    Object.values(data.visits || {}).forEach(card => { this.visits = this.visits.map(v => v.uuid === card.uuid ? card : v); });
                    this.persist();
                } catch (error) { this.message = error.message || 'Could not send yet.'; }
                this.syncing = false;
            },
            clearPhone() { try { localStorage.removeItem(KEY + '-state'); } catch (e) {} window.location.reload(); }
        };
    }
</script>
@endsection
