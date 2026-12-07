@extends('layouts.metronic.app')

@section('title', 'Sell · '.$register->name)

@section('content')
<div x-data="posSell(@js($config))" x-init="init()" class="flex flex-col gap-4" x-on:keydown.escape.window="closeDialogs()">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h1 class="text-lg font-bold text-foreground">{{ $register->name }}</h1>
            <p class="text-xs text-muted-foreground">Shift opened {{ $shift->opened_at->format('H:i') }} · <a href="{{ route('point-of-sale.shifts.show', $shift->uuid) }}" class="underline">Shift</a> · <a href="{{ route('point-of-sale.sales.index') }}" class="underline">Sales</a></p>
        </div>
        <div class="flex gap-2">
            <button type="button" class="kt-btn kt-btn-sm kt-btn-outline" x-on:click="openHeld()">Held baskets</button>
            <button type="button" class="kt-btn kt-btn-sm kt-btn-outline" x-on:click="holdOpen = true" x-bind:disabled="lines.length === 0">Hold</button>
        </div>
    </div>

    <div x-show.important="error" x-cloak class="rounded-lg bg-red-50 p-3 text-sm text-red-700" x-text="error"></div>

    <div class="grid gap-4 lg:grid-cols-5">
        {{-- Items: search or scan, categories, quick keys --}}
        <div class="flex flex-col gap-3 lg:col-span-3">
            <div class="kt-card"><div class="kt-card-content grid gap-3">
                <input x-ref="search" x-model="term" x-on:input.debounce.250ms="search()" x-on:keydown.enter.prevent="enter()"
                       type="search" autocomplete="off" class="kt-input text-base"
                       placeholder="{{ ($config['features']['barcodes'] ?? false) ? 'Scan a barcode or type a name' : 'Type an item name' }}">
                <div x-show.important="results.length > 0" x-cloak class="grid gap-1">
                    <template x-for="item in results" x-bind:key="item.id">
                        <button type="button" class="flex justify-between rounded-lg bg-muted/30 px-3 py-2 text-left text-sm hover:bg-muted/50" x-on:click="add(item)">
                            <span x-text="item.name"></span><span x-text="money(item.price)"></span>
                        </button>
                    </template>
                </div>
            </div></div>

            <template x-if="config.quickKeys.length > 0">
                <div class="kt-card"><div class="kt-card-content grid gap-3">
                    <div class="flex flex-wrap gap-2" x-show.important="config.categories.length > 0">
                        <button type="button" class="kt-btn kt-btn-xs" x-bind:class="category === null ? 'kt-btn-primary' : 'kt-btn-outline'" x-on:click="category = null">All</button>
                        <template x-for="cat in config.categories" x-bind:key="cat.id">
                            <button type="button" class="kt-btn kt-btn-xs" x-bind:class="category === cat.id ? 'kt-btn-primary' : 'kt-btn-outline'" x-on:click="category = cat.id" x-text="cat.name"></button>
                        </template>
                    </div>
                    <div class="grid grid-cols-3 gap-2 sm:grid-cols-4 xl:grid-cols-5">
                        <template x-for="item in quickKeys()" x-bind:key="item.id">
                            <button type="button" class="flex min-h-16 flex-col justify-between rounded-lg bg-muted/30 p-2 text-left text-sm hover:bg-muted/50" x-on:click="add(item)">
                                <span class="font-medium" x-text="item.name"></span><span class="text-xs text-muted-foreground" x-text="money(item.price)"></span>
                            </button>
                        </template>
                    </div>
                </div></div>
            </template>
        </div>

        {{-- Basket and totals --}}
        <div class="flex flex-col gap-3 lg:col-span-2">
            <div class="kt-card"><div class="kt-card-content grid gap-2">
                <template x-if="lines.length === 0"><p class="py-6 text-center text-sm text-muted-foreground">Scan or pick an item to start.</p></template>
                <template x-for="(line, index) in lines" x-bind:key="line.key">
                    <div class="grid gap-1 rounded-lg bg-muted/30 p-2 text-sm">
                        <div class="flex justify-between gap-2"><span class="font-medium" x-text="line.name"></span><span x-text="money(lineTotal(index))"></span></div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button type="button" class="kt-btn kt-btn-xs kt-btn-outline" x-on:click="step(index, -1)" aria-label="One fewer">−</button>
                            <input type="number" min="0.001" step="0.001" class="kt-input w-20" x-model.number="line.quantity" x-on:change="changed()" aria-label="Quantity">
                            <button type="button" class="kt-btn kt-btn-xs kt-btn-outline" x-on:click="step(index, 1)" aria-label="One more">+</button>
                            <span class="text-xs text-muted-foreground" x-text="'× ' + money(line.price)"></span>
                            <button type="button" class="ml-auto text-xs underline" x-on:click="line.showDiscount = ! line.showDiscount">Discount</button>
                            <button type="button" class="text-xs text-red-600 underline" x-on:click="remove(index)">Remove</button>
                        </div>
                        <div x-show.important="line.showDiscount" x-cloak class="flex items-center gap-2 text-xs">
                            <input type="number" min="0" step="0.5" class="kt-input w-20" placeholder="%" x-model.number="line.discountPercent" x-on:change="changed()"> % off this line
                        </div>
                    </div>
                </template>
            </div></div>

            <div class="kt-card"><div class="kt-card-content grid gap-1 text-sm">
                <div class="flex items-center justify-between gap-2 text-xs"><span>Basket discount %</span><input type="number" min="0" step="0.5" class="kt-input w-20" x-model.number="basketPercent" x-on:change="changed()"></div>
                <div class="flex justify-between" x-show.important="totals && totals.discount_total" x-cloak><span class="text-muted-foreground">Discount</span><span x-text="totals ? '−' + money(totals.discount_total) : ''"></span></div>
                <div class="flex justify-between"><span class="text-muted-foreground">Tax included</span><span x-text="totals ? money(totals.tax_total) : '—'"></span></div>
                <div class="flex justify-between text-xl font-bold"><span>Total</span><span x-text="totals ? money(totals.total) : money(0)"></span></div>
                <p class="text-xs text-amber-700" x-show.important="totals && totals.needs_approval" x-cloak>This discount needs a manager's PIN.</p>
                <button type="button" class="kt-btn kt-btn-primary mt-2 w-full py-3 text-base" x-bind:disabled="! totals || busy" x-on:click="openPay()">Pay</button>
                <button type="button" class="text-xs text-muted-foreground underline" x-show.important="lines.length > 0" x-on:click="clear()">Clear basket</button>
            </div></div>
        </div>
    </div>

    {{-- Pay panel --}}
    <div x-show.important="payOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
        <div class="kt-card w-full max-w-lg"><div class="kt-card-content grid gap-4 text-sm">
            <template x-if="done">
                <div class="grid gap-3 text-center">
                    <p class="text-muted-foreground">Sale <span class="font-semibold" x-text="done.number"></span> complete</p>
                    <p class="text-3xl font-bold" x-show.important="done.change_given > 0" x-text="'Change ' + money(done.change_given)"></p>
                    <div class="flex justify-center gap-2">
                        <a class="kt-btn kt-btn-outline" x-bind:href="config.urls.print.replace('__SALE__', done.uuid)" target="_blank">Print receipt</a>
                        <a class="kt-btn kt-btn-outline" x-bind:href="config.urls.receipt.replace('__SALE__', done.uuid)" target="_blank">Email or text</a>
                        <button type="button" class="kt-btn kt-btn-primary" x-on:click="newSale()">New sale</button>
                    </div>
                </div>
            </template>

            <template x-if="! done && momo">
                <div class="grid gap-3 text-center">
                    <p class="font-semibold">Waiting for the customer to approve on their phone…</p>
                    <p class="text-xs text-muted-foreground" x-text="momo.text"></p>
                    <p class="text-xs text-red-600" x-show.important="momo.failed" x-text="momo.failed"></p>
                    <div class="flex justify-center gap-2">
                        <button type="button" class="kt-btn kt-btn-outline" x-on:click="checkMomo()">Check now</button>
                        <button type="button" class="kt-btn kt-btn-outline" x-show.important="momo.failed" x-on:click="momoOtherWay()">Pay another way</button>
                        <button type="button" class="kt-btn kt-btn-outline" x-on:click="cancelMomo()">Cancel sale</button>
                    </div>
                </div>
            </template>

            <template x-if="! done && ! momo">
                <div class="grid gap-3">
                    <div class="flex items-baseline justify-between"><span class="text-muted-foreground">To pay</span><span class="text-2xl font-bold" x-text="money(remaining())"></span></div>
                    <div class="flex flex-wrap gap-2">
                        <template x-for="(label, key) in config.methods" x-bind:key="key">
                            <button type="button" class="kt-btn kt-btn-sm" x-bind:class="method === key ? 'kt-btn-primary' : 'kt-btn-outline'" x-on:click="method = key; entry = ''; reference = ''" x-text="label"></button>
                        </template>
                    </div>

                    <div x-show.important="method === 'cash'" class="grid gap-2">
                        <label class="grid gap-1 text-xs">Cash handed over<input type="number" step="0.01" min="0" class="kt-input text-lg" x-model="entry" x-ref="tendered"></label>
                        <div class="flex flex-wrap gap-2">
                            <template x-for="amount in quickCash()" x-bind:key="amount">
                                <button type="button" class="kt-btn kt-btn-xs kt-btn-outline" x-on:click="entry = (amount / 100).toFixed(2)" x-text="money(amount)"></button>
                            </template>
                        </div>
                        <p class="text-2xl font-bold" x-show.important="cashChange() > 0" x-text="'Change ' + money(cashChange())"></p>
                    </div>

                    <div x-show.important="method === 'card' || method === 'momo_manual'" class="grid gap-2 sm:grid-cols-2">
                        <label class="grid gap-1 text-xs">Amount<input type="number" step="0.01" min="0" class="kt-input" x-model="entry" x-bind:placeholder="(remaining() / 100).toFixed(2)"></label>
                        <label class="grid gap-1 text-xs" x-text="method === 'card' ? 'Card machine reference' : 'Transfer reference'"></label>
                        <input class="kt-input sm:col-span-2" x-model="reference" maxlength="120" placeholder="Reference">
                    </div>

                    <div x-show.important="method === 'momo_prompt'" class="grid gap-2 sm:grid-cols-2">
                        <label class="grid gap-1 text-xs">Customer's number<input type="tel" class="kt-input" x-model="phone" placeholder="024 412 3456"></label>
                        <label class="grid gap-1 text-xs">Network<select class="kt-input" x-model="provider"><template x-for="(label, key) in config.providers" x-bind:key="key"><option x-bind:value="key" x-text="label"></option></template></select></label>
                        <p class="text-xs text-muted-foreground sm:col-span-2">The whole total is sent as one prompt.</p>
                    </div>

                    <template x-if="payments.length > 0">
                        <ul class="grid gap-1 rounded-lg bg-muted/30 p-2 text-xs">
                            <template x-for="(payment, index) in payments" x-bind:key="index">
                                <li class="flex justify-between"><span x-text="config.methods[payment.method] + (payment.reference ? ' · ' + payment.reference : '')"></span><span><span x-text="money(payment.amount)"></span> <button type="button" class="underline" x-on:click="payments.splice(index, 1)">remove</button></span></li>
                            </template>
                        </ul>
                    </template>

                    <div class="flex flex-wrap justify-end gap-2">
                        <button type="button" class="kt-btn kt-btn-outline" x-on:click="payOpen = false">Back</button>
                        <button type="button" class="kt-btn kt-btn-outline" x-show.important="method === 'card' || method === 'momo_manual'" x-on:click="addPayment()">Add as part payment</button>
                        <button type="button" class="kt-btn kt-btn-primary" x-bind:disabled="busy" x-on:click="method === 'momo_prompt' ? startMomo() : complete()" x-text="method === 'momo_prompt' ? 'Send prompt' : 'Complete sale'"></button>
                    </div>
                </div>
            </template>
        </div></div>
    </div>

    <iframe x-ref="printer" class="hidden" title="Receipt printer"></iframe>

    {{-- Manager PIN --}}
    <div x-show.important="approvalOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
        <div class="kt-card w-full max-w-sm"><div class="kt-card-content grid gap-3 text-sm">
            <h2 class="font-semibold">Manager approval</h2>
            <p class="text-xs text-muted-foreground" x-text="approvalReason"></p>
            <select class="kt-input" x-model="approval.user_id"><option value="">Choose a manager</option><template x-for="manager in config.managers" x-bind:key="manager.id"><option x-bind:value="manager.id" x-text="manager.name"></option></template></select>
            <input type="password" inputmode="numeric" maxlength="6" autocomplete="off" class="kt-input text-center text-lg tracking-widest" placeholder="PIN" x-model="approval.pin" x-on:keydown.enter.prevent="approve()">
            <div class="flex justify-end gap-2"><button type="button" class="kt-btn kt-btn-outline" x-on:click="approvalOpen = false">Cancel</button><button type="button" class="kt-btn kt-btn-primary" x-on:click="approve()">Approve</button></div>
        </div></div>
    </div>

    {{-- Hold and held baskets --}}
    <div x-show.important="holdOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
        <div class="kt-card w-full max-w-sm"><div class="kt-card-content grid gap-3 text-sm">
            <h2 class="font-semibold">Hold this basket</h2>
            <input class="kt-input" maxlength="80" x-model="holdLabel" placeholder="A name to find it again, e.g. lady in blue" x-on:keydown.enter.prevent="hold()">
            <div class="flex justify-end gap-2"><button type="button" class="kt-btn kt-btn-outline" x-on:click="holdOpen = false">Cancel</button><button type="button" class="kt-btn kt-btn-primary" x-on:click="hold()">Hold</button></div>
        </div></div>
    </div>
    <div x-show.important="heldOpen" x-cloak class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
        <div class="kt-card w-full max-w-sm"><div class="kt-card-content grid gap-2 text-sm">
            <h2 class="font-semibold">Held baskets</h2>
            <p class="text-xs text-muted-foreground" x-show.important="held.length === 0">Nothing on hold.</p>
            <template x-for="basket in held" x-bind:key="basket.uuid">
                <button type="button" class="flex justify-between rounded-lg bg-muted/30 px-3 py-2 text-left hover:bg-muted/50" x-on:click="take(basket.uuid)">
                    <span x-text="basket.label"></span><span class="text-xs text-muted-foreground" x-text="basket.lines + ' item(s) · ' + basket.held_at"></span>
                </button>
            </template>
            <div class="flex justify-end"><button type="button" class="kt-btn kt-btn-outline" x-on:click="heldOpen = false">Close</button></div>
        </div></div>
    </div>
</div>
@endsection

@push('scripts')
<script>
    function posSell(config) {
        const OFFLINE = 'Connection lost. Your basket is kept; press Pay again when you are back online.';
        return {
            config, term: '', results: [], category: null, lines: [], basketPercent: 0, totals: null, error: '', busy: false,
            reference: '', clientReference: crypto.randomUUID(), payOpen: false, method: 'cash', entry: '', payments: [],
            phone: '', provider: 'mtn', momo: null, done: null, approvalOpen: false, approvalReason: '', approval: { user_id: '', pin: '' },
            pendingAction: null, holdOpen: false, holdLabel: '', heldOpen: false, held: [], quoteTimer: null, nextKey: 1,

            init() { this.focus(); },
            focus() { this.$nextTick(() => this.$refs.search && this.$refs.search.focus()); },
            money(minor) {
                return new Intl.NumberFormat(undefined, { style: 'currency', currency: this.config.currency }).format((minor || 0) / 100);
            },
            async call(url, options = {}) {
                let response;
                try {
                    response = await fetch(url, { ...options, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content, ...(options.headers || {}) } });
                } catch (e) {
                    throw new Error(OFFLINE);
                }
                const body = await response.json().catch(() => ({}));
                if (! response.ok) {
                    const error = new Error(body.message || 'Something went wrong. Try again.');
                    error.status = response.status;
                    throw error;
                }
                return body;
            },
            quickKeys() { return this.config.quickKeys.filter((item) => this.category === null || item.category_id === this.category); },
            async search() {
                if (this.term.trim().length < 2) { this.results = []; return; }
                try { this.results = (await this.call(this.config.urls.search + '?q=' + encodeURIComponent(this.term))).items; } catch (e) { this.error = e.message; }
            },
            async enter() {
                const term = this.term.trim();
                if (term === '') { return; }
                if (this.config.features.barcodes && /^[0-9A-Za-z-]{4,}$/.test(term)) {
                    try { const found = await this.call(this.config.urls.barcode.replace('__CODE__', encodeURIComponent(term))); this.add(found.item); return; } catch (e) { if (e.status !== 404) { this.error = e.message; return; } }
                }
                await this.search();
                if (this.results.length > 0) { this.add(this.results[0]); } else { this.error = 'Nothing found for "' + term + '".'; }
            },
            add(item) {
                const existing = this.lines.find((line) => line.pos_item_id === item.id && ! line.discountPercent);
                if (existing) { existing.quantity = Math.round((Number(existing.quantity) + 1) * 1000) / 1000; } else {
                    this.lines.push({ key: this.nextKey++, pos_item_id: item.id, name: item.name, price: item.price, quantity: 1, discountPercent: 0, showDiscount: false });
                }
                this.term = ''; this.results = []; this.error = '';
                this.changed(); this.focus();
            },
            step(index, by) { const line = this.lines[index]; line.quantity = Math.max(0, Math.round((Number(line.quantity) + by) * 1000) / 1000); if (line.quantity === 0) { this.remove(index); } else { this.changed(); } },
            remove(index) { this.lines.splice(index, 1); this.changed(); this.focus(); },
            clear() { this.lines = []; this.basketPercent = 0; this.changed(); this.focus(); },
            lineTotal(index) { const line = this.totals && this.totals.lines[index]; return line ? line.line_total : Math.round(this.lines[index].price * this.lines[index].quantity); },
            basket() {
                return {
                    lines: this.lines.map((line) => ({ pos_item_id: line.pos_item_id, quantity_thousandths: Math.round(Number(line.quantity) * 1000), discount: line.discountPercent > 0 ? { type: 'percent', value: Math.round(line.discountPercent * 100) } : null })),
                    basket_discount: this.basketPercent > 0 ? { type: 'percent', value: Math.round(this.basketPercent * 100) } : null,
                };
            },
            changed() {
                this.payments = []; this.clientReference = this.momo || this.done ? this.clientReference : crypto.randomUUID();
                clearTimeout(this.quoteTimer);
                if (this.lines.length === 0) { this.totals = null; return; }
                this.quoteTimer = setTimeout(() => this.quote(), 250);
            },
            async quote() {
                try { this.totals = (await this.call(this.config.urls.quote, { method: 'POST', body: JSON.stringify(this.basket()) })).totals; this.error = ''; } catch (e) { this.totals = null; this.error = e.message; }
            },
            due() { const allCash = this.method === 'cash' && this.payments.every((p) => p.method === 'cash'); return this.totals.total + (allCash && this.config.cashRounding !== 'none' ? this.totals.cash_rounding : 0); },
            remaining() { return this.totals ? Math.max(0, this.due() - this.payments.reduce((sum, p) => sum + p.amount, 0)) : 0; },
            cashChange() { const tendered = Math.round(Number(this.entry || 0) * 100); return Math.max(0, tendered - this.remaining()); },
            quickCash() {
                const due = this.remaining(); const notes = [100, 200, 500, 1000, 2000, 5000, 10000, 20000];
                return [due, ...notes.map((n) => Math.ceil(due / n) * n).filter((v, i, all) => v > due && all.indexOf(v) === i)].slice(0, 5);
            },
            openPay() { this.payOpen = true; this.method = 'cash'; this.entry = ''; this.$nextTick(() => this.$refs.tendered && this.$refs.tendered.focus()); },
            addPayment() {
                const amount = this.entry === '' ? this.remaining() : Math.round(Number(this.entry) * 100);
                if (amount <= 0) { return; }
                this.payments.push({ method: this.method, amount: Math.min(amount, this.remaining()), reference: this.reference });
                this.entry = ''; this.reference = ''; this.method = 'cash';
            },
            finalPayments() {
                const payments = [...this.payments];
                if (this.method === 'cash') {
                    const tendered = this.entry === '' ? this.remaining() : Math.round(Number(this.entry) * 100);
                    payments.push({ method: 'cash', amount: Math.min(tendered, this.remaining()), tendered });
                } else if (this.remaining() > 0) {
                    payments.push({ method: this.method, amount: this.entry === '' ? this.remaining() : Math.round(Number(this.entry) * 100), reference: this.reference });
                }
                return payments;
            },
            withApproval(body) { return this.approval.user_id && this.approval.pin ? { ...body, approval: { ...this.approval } } : body; },
            needsApproval(error, retry) {
                if (! /approval/.test(error.message)) { return false; }
                this.approvalReason = error.message; this.approval.pin = ''; this.pendingAction = retry; this.approvalOpen = true;
                return true;
            },
            approve() { this.approvalOpen = false; const retry = this.pendingAction; this.pendingAction = null; if (retry) { retry(); } },
            printed(sale) {
                if (this.config.autoPrint && this.$refs.printer) { this.$refs.printer.src = this.config.urls.print.replace('__SALE__', sale.uuid); }
                return sale;
            },
            async complete() {
                this.busy = true; this.error = '';
                const body = this.withApproval({ register_id: this.config.registerId, client_reference: this.clientReference, ...this.basket(), contact_id: null, payments: this.finalPayments() });
                try {
                    this.done = this.printed((await this.call(this.config.urls.complete, { method: 'POST', body: JSON.stringify(body) })).sale);
                } catch (e) {
                    if (! this.needsApproval(e, () => this.complete())) { this.error = e.message; this.payOpen = e.message !== OFFLINE; }
                } finally { this.busy = false; }
            },
            async startMomo() {
                this.busy = true; this.error = '';
                const body = this.withApproval({ register_id: this.config.registerId, client_reference: this.clientReference, ...this.basket(), contact_id: null, phone: this.phone, provider: this.provider });
                try {
                    const result = await this.call(this.config.urls.momo, { method: 'POST', body: JSON.stringify(body) });
                    this.momo = { sale: result.sale, text: result.display_text || '', failed: '', started: Date.now() };
                    this.watchMomo(result.sale);
                } catch (e) {
                    if (! this.needsApproval(e, () => this.startMomo())) { this.error = e.message; }
                } finally { this.busy = false; }
            },
            watchMomo(sale) {
                if (sale.status === 'completed') { this.done = this.printed(sale); this.momo = null; return; }
                if (sale.payments.some((p) => p.method === 'momo_prompt' && p.status === 'failed')) { this.momo.failed = 'The customer did not approve, or the payment failed.'; return; }
                if (Date.now() - this.momo.started > 120000) { this.momo.failed = 'No answer after two minutes. Check again, or take another payment.'; return; }
                setTimeout(() => this.momo && ! this.momo.failed && this.checkMomo(), 3000);
            },
            async checkMomo() {
                try { const result = await this.call(this.config.urls.momoStatus.replace('__SALE__', this.momo.sale.uuid)); this.momo.sale = result.sale; this.watchMomo(result.sale); } catch (e) { this.error = e.message; }
            },
            async momoOtherWay() {
                const sale = this.momo.sale; const cash = this.totals.total;
                try {
                    this.done = (await this.call(this.config.urls.pay.replace('__SALE__', sale.uuid), { method: 'POST', body: JSON.stringify({ payments: [{ method: 'cash', amount: cash, tendered: cash }] }) })).sale;
                    this.momo = null;
                } catch (e) { this.error = e.message; }
            },
            async cancelMomo() {
                try { await this.call(this.config.urls.cancel.replace('__SALE__', this.momo.sale.uuid), { method: 'POST' }); this.momo = null; this.payOpen = false; this.clientReference = crypto.randomUUID(); } catch (e) { this.error = e.message; }
            },
            newSale() {
                this.done = null; this.momo = null; this.payOpen = false; this.payments = []; this.approval = { user_id: '', pin: '' };
                this.lines = []; this.basketPercent = 0; this.totals = null; this.clientReference = crypto.randomUUID(); this.focus();
            },
            async hold() {
                try {
                    await this.call(this.config.urls.held, { method: 'POST', body: JSON.stringify({ register_id: this.config.registerId, label: this.holdLabel, payload: { lines: this.lines, basketPercent: this.basketPercent } }) });
                    this.holdOpen = false; this.holdLabel = ''; this.newSale();
                } catch (e) { this.error = e.message; }
            },
            async openHeld() {
                try { this.held = (await this.call(this.config.urls.held + '?register_id=' + this.config.registerId)).held; this.heldOpen = true; } catch (e) { this.error = e.message; }
            },
            async take(uuid) {
                try {
                    const result = await this.call(this.config.urls.held + '/' + uuid + '?register_id=' + this.config.registerId, { method: 'DELETE' });
                    this.newSale(); this.lines = result.payload.lines || []; this.basketPercent = result.payload.basketPercent || 0; this.heldOpen = false; this.changed();
                } catch (e) { this.error = e.message; }
            },
            closeDialogs() { this.approvalOpen = false; this.holdOpen = false; this.heldOpen = false; if (! this.momo && ! this.done) { this.payOpen = false; } },
        };
    }
</script>
@endpush
