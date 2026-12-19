@extends('layouts.app')
@section('title','Supplier reconciliation')
@section('content')
<div class="wrap">
    <div class="row" style="margin-bottom:18px">
        <div>
            <h1 class="title">Supplier reconciliation</h1>
            <p class="muted">Review unresolved supplier transactions, missing references or attempts, unsettled platform records, and differences between configured cost estimates and settled costs.</p>
        </div>
        <div class="actions">
            <a class="btn secondary" href="{{ route('platform.integrations.transactions') }}">Supplier transactions</a>
            <a class="btn secondary" href="{{ route('platform.integrations') }}">Supplier integrations</a>
        </div>
    </div>

    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:16px 0">
        <a class="card" href="{{ route('platform.integrations.reconciliation',['issue'=>'open'] + request()->except('page')) }}"><div class="muted">Open / unresolved</div><div class="title" style="font-size:28px">{{ number_format($counts['open']) }}</div></a>
        <a class="card" href="{{ route('platform.integrations.reconciliation',['issue'=>'missing_reference'] + request()->except('page')) }}"><div class="muted">Missing supplier reference</div><div class="title" style="font-size:28px">{{ number_format($counts['missing_reference']) }}</div></a>
        <a class="card" href="{{ route('platform.integrations.reconciliation',['issue'=>'missing_attempt'] + request()->except('page')) }}"><div class="muted">Missing supplier attempt</div><div class="title" style="font-size:28px">{{ number_format($counts['missing_attempt']) }}</div></a>
        <a class="card" href="{{ route('platform.integrations.reconciliation',['issue'=>'cost_variance'] + request()->except('page')) }}"><div class="muted">Settled cost differs from estimate</div><div class="title" style="font-size:28px">{{ number_format($counts['cost_variance']) }}</div></a>
        <a class="card" href="{{ route('platform.integrations.reconciliation',['issue'=>'missing_settlement'] + request()->except('page')) }}"><div class="muted">Missing settlement journal</div><div class="title" style="font-size:28px">{{ number_format($counts['missing_settlement']) }}</div></a>
    </div>

    <form method="get" class="card row" style="margin:16px 0;align-items:end">
        <div class="field" style="margin:0;min-width:200px;flex:1">
            <label>Supplier</label>
            <select name="provider_id">
                <option value="">All suppliers</option>
                @foreach($providers as $provider)
                    <option value="{{ $provider->id }}" @selected((string)request('provider_id') === (string)$provider->id)>{{ $provider->name }} ({{ $provider->environment }})</option>
                @endforeach
            </select>
        </div>
        <div class="field" style="margin:0;min-width:220px;flex:1">
            <label>Reconciliation issue</label>
            <select name="issue">
                <option value="">All supplier transactions</option>
                <option value="open" @selected(request('issue') === 'open')>Open / unresolved</option>
                <option value="missing_reference" @selected(request('issue') === 'missing_reference')>Missing supplier reference</option>
                <option value="missing_attempt" @selected(request('issue') === 'missing_attempt')>Missing supplier attempt</option>
                <option value="cost_variance" @selected(request('issue') === 'cost_variance')>Settled cost differs from estimate</option>
                <option value="missing_settlement" @selected(request('issue') === 'missing_settlement')>Missing settlement journal</option>
            </select>
        </div>
        <button class="btn" type="submit">Apply filters</button>
        <a class="btn secondary" href="{{ route('platform.integrations.reconciliation') }}">Clear</a>
    </form>

    <div class="table-wrap">
        <table>
            <thead>
                <tr>
                    <th>Transaction / tenant</th>
                    <th>Supplier / service</th>
                    <th>Platform / supplier status</th>
                    <th>Supplier reference</th>
                    <th>Sell amount</th>
                    <th>Estimated / settled cost</th>
                    <th>Settlement</th>
                    <th>Review</th>
                </tr>
            </thead>
            <tbody>
            @forelse($transactions as $tx)
                @php
                    $missingAttempt = in_array($tx->transaction_status, ['reserved','submitted','pending'], true) && !$tx->attempt_id;
                    $missingReference = in_array($tx->transaction_status, ['submitted','pending'], true) && !$tx->transaction_provider_reference && !$tx->attempt_provider_reference;
                    $costVariance = $tx->transaction_status === 'successful' && $tx->settled_cost_minor !== null && $tx->expected_cost_minor !== null && (int)$tx->settled_cost_minor !== (int)$tx->expected_cost_minor;
                    $missingSettlement = in_array($tx->transaction_status, ['successful','failed'], true) && !$tx->settlement_journal_id;
                @endphp
                <tr>
                    <td><strong>{{ $tx->reference }}</strong><div class="muted">{{ $tx->tenant_name ?? 'Direct customer' }}</div><div class="muted">{{ $tx->created_at }}</div></td>
                    <td>{{ $tx->provider_name ?? 'Supplier unavailable' }}<div class="muted">{{ $tx->provider_environment ?? '—' }} · {{ $tx->service_name }}</div></td>
                    <td><span class="pill {{ $tx->transaction_status }}">{{ $tx->transaction_status }}</span><div class="muted">Latest attempt: {{ $tx->attempt_status ?? 'None recorded' }}</div></td>
                    <td>{{ $tx->transaction_provider_reference ?: ($tx->attempt_provider_reference ?: 'Not supplied') }}</td>
                    <td>{{ $tx->currency }} {{ number_format($tx->sell_minor / 100, 2) }}</td>
                    <td>
                        <div>Estimate: {{ $tx->expected_cost_minor === null ? 'Not recorded' : $tx->currency.' '.number_format($tx->expected_cost_minor / 100, 2) }}</div>
                        <div class="muted">Settled: {{ $tx->settled_cost_minor === null ? 'Not settled' : $tx->currency.' '.number_format($tx->settled_cost_minor / 100, 2) }}</div>
                        @if($costVariance)<strong>Variance: {{ $tx->currency }} {{ number_format(((int)$tx->settled_cost_minor - (int)$tx->expected_cost_minor) / 100, 2) }}</strong>@endif
                    </td>
                    <td>{{ $tx->settlement_journal_id ? 'Journal #'.$tx->settlement_journal_id : (in_array($tx->transaction_status, ['successful','failed'], true) ? 'Missing journal' : 'Not due yet') }}</td>
                    <td style="min-width:190px">
                        @if($missingAttempt)<div class="muted">No supplier attempt recorded.</div>@endif
                        @if($missingReference)<div class="muted">No supplier reference: manual supplier lookup required.</div>@endif
                        @if($costVariance)<div class="muted">Settled cost differs from original estimate.</div>@endif
                        @if($missingSettlement)<div class="muted">Terminal transaction has no settlement journal.</div>@endif
                        @if(!$missingAttempt && !$missingReference && !$costVariance && !$missingSettlement)
                            <span class="muted">{{ in_array($tx->transaction_status, ['reserved','submitted','pending'], true) ? 'Awaiting final supplier outcome' : 'No exception detected' }}</span>
                        @endif
                        <a href="{{ route('platform.integrations.transactions',['reference'=>$tx->reference]) }}">Open supplier attempt history</a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="8">No supplier transactions match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div style="margin-top:18px">{{ $transactions->links() }}</div>
    <p class="muted" style="margin-top:16px">This is a read-only reconciliation view based on platform transaction, attempt and ledger records. A cost variance compares the configured cost snapshot with the final cost recorded at settlement; it is not a direct supplier invoice or bank-statement match. No purchases, retries, refunds or ledger adjustments are triggered here.</p>
</div>
@endsection
