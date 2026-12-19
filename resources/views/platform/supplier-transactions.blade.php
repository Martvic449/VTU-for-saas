@extends('layouts.app')
@section('title','Supplier transaction operations')
@section('content')
<div class="wrap">
    <div class="row" style="margin-bottom:18px">
        <div>
            <h1 class="title">Supplier transaction operations</h1>
            <p class="muted">Review every supplier attempt, compare supplier references and outcomes, and safely requery only the latest unresolved attempt. Requery never resubmits a purchase.</p>
        </div>
        <div class="actions">
            <a class="btn secondary" href="{{ route('platform.integrations.reconciliation') }}">Supplier reconciliation</a>
            <a class="btn secondary" href="{{ route('platform.integrations') }}">Back to supplier integrations</a>
            <a class="btn secondary" href="{{ route('platform.transactions') }}">All platform transactions</a>
        </div>
    </div>

    @if(session('status'))<div class="alert">{{ session('status') }}</div>@endif
    @if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif

    <form method="get" class="card row" style="margin:16px 0;align-items:end">
        <div class="field" style="margin:0;min-width:190px;flex:1">
            <label>Supplier</label>
            <select name="provider_id">
                <option value="">All suppliers</option>
                @foreach($providers as $provider)
                    <option value="{{ $provider->id }}" @selected((string)request('provider_id') === (string)$provider->id)>{{ $provider->name }} ({{ $provider->environment }})</option>
                @endforeach
            </select>
        </div>
        <div class="field" style="margin:0;min-width:160px">
            <label>Attempt status</label>
            <select name="status">
                <option value="">All statuses</option>
                @foreach(['submitted','pending','successful','failed'] as $status)
                    <option value="{{ $status }}" @selected(request('status') === $status)>{{ ucfirst($status) }}</option>
                @endforeach
            </select>
        </div>
        <div class="field" style="margin:0;min-width:220px;flex:1">
            <label>Transaction / supplier reference</label>
            <input name="reference" value="{{ request('reference') }}" maxlength="150" placeholder="Search either reference">
        </div>
        <button class="btn" type="submit">Filter attempts</button>
        <a class="btn secondary" href="{{ route('platform.integrations.transactions') }}">Clear</a>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Transaction / tenant</th>
                    <th>Supplier / environment</th>
                    <th>Service / attempt</th>
                    <th>Attempt status</th>
                    <th>Supplier reference</th>
                    <th>Sell / estimated cost</th>
                    <th>Started / finished</th>
                    <th>Action / exchange</th>
                </tr>
            </thead>
            <tbody>
            @forelse($attempts as $attempt)
                <tr>
                    <td>
                        <strong>{{ $attempt->transaction_reference }}</strong>
                        <div class="muted">{{ $attempt->tenant_name ?? 'Direct customer' }}</div>
                        <div class="muted">Transaction: {{ $attempt->transaction_status }}</div>
                    </td>
                    <td>{{ $attempt->provider_name }}<div class="muted">{{ $attempt->provider_environment }}</div></td>
                    <td>{{ $attempt->service_name }}<div class="muted">Attempt #{{ $attempt->attempt_number }}</div></td>
                    <td><span class="pill {{ $attempt->status }}">{{ $attempt->status }}</span></td>
                    <td>{{ $attempt->provider_reference ?: 'Not supplied' }}</td>
                    <td>
                        {{ $attempt->currency }} {{ number_format($attempt->sell_minor / 100, 2) }}
                        <div class="muted">Cost: {{ $attempt->cost_minor === null ? 'Unknown' : $attempt->currency.' '.number_format($attempt->cost_minor / 100, 2) }}</div>
                    </td>
                    <td>
                        {{ $attempt->started_at ?? $attempt->created_at }}
                        <div class="muted">{{ $attempt->finished_at ? 'Finished '.$attempt->finished_at : 'Not finished' }}</div>
                    </td>
                    <td style="min-width:220px">
                        @if((int)$attempt->id === (int)$attempt->latest_attempt_id && in_array($attempt->status, ['submitted','pending'], true) && in_array($attempt->transaction_status, ['submitted','pending'], true) && $attempt->provider_reference && $attempt->transaction_provider_reference && auth()->user()->hasAnyRole(['super-admin','operations-admin']))
                            <form method="post" action="{{ route('platform.transactions.requery', $attempt->transaction_id) }}" style="display:grid;gap:6px;margin-bottom:8px">
                                @csrf
                                <input name="reason" required minlength="8" maxlength="500" placeholder="Reason for status requery">
                                <button class="btn secondary" type="submit">Requery supplier status</button>
                            </form>
                        @elseif(in_array($attempt->status, ['submitted','pending'], true))
                            <span class="muted">Manual review required; no safe requery reference.</span>
                        @else
                            <span class="muted">No action required</span>
                        @endif
                        @if($attempt->request_redacted || $attempt->response_redacted || $attempt->error_message)
                            <details style="margin-top:7px">
                                <summary style="cursor:pointer;font-weight:600">View redacted exchange</summary>
                                @if($attempt->request_redacted)
                                    <strong>Request</strong>
                                    <pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f7f8fb;padding:9px;border-radius:8px;font-size:11px">{{ json_encode(json_decode($attempt->request_redacted, true) ?? $attempt->request_redacted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                                @endif
                                @if($attempt->response_redacted)
                                    <strong>Response</strong>
                                    <pre style="white-space:pre-wrap;overflow-wrap:anywhere;background:#f7f8fb;padding:9px;border-radius:8px;font-size:11px">{{ json_encode(json_decode($attempt->response_redacted, true) ?? $attempt->response_redacted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                                @endif
                                @if($attempt->error_message)
                                    <strong>Recorded error</strong>
                                    <p class="muted">{{ $attempt->error_message }}</p>
                                @endif
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">No supplier attempts match these filters. Supplier attempts will appear here after a purchase has been routed to a provider.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div style="margin-top:18px">{{ $attempts->links() }}</div>
    <p class="muted" style="margin-top:16px">This page is a monitoring and status-requery tool. It does not create purchases, retry ambiguous requests, or expose supplier credentials. Request and response payloads are shown only from the redacted audit fields.</p>
</div>
@endsection
