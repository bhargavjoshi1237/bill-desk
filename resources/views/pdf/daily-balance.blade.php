@extends('pdf.layout')
@php use App\Enums\DailyBalanceKind; use App\Support\Money; @endphp

@section('title', 'Daily balance')
@section('subtitle', 'Opening balance on '.$day->format('d-m-Y'))

@section('content')
    <table class="stats">
        <tr>
            <td><div class="muted">Portal &amp; account balances</div><div class="value">{{ Money::format($balances_total) }}</div><div class="muted">{{ $balances->count() }} lines</div></td>
            <td><div class="muted">Customer advance (jama)</div><div class="value">{{ Money::format($advance_total) }}</div></td>
            <td><div class="muted">Customer due</div><div class="value danger">{{ Money::format($due_total) }}</div></td>
            <td><div class="muted">Grand total</div><div class="value">{{ Money::format($grand_total) }}</div><div class="muted">Balances + due &minus; advance</div></td>
        </tr>
    </table>

    <table class="two-col">
        <tr>
            <td>
                <h2>Portal &amp; account balances</h2>
                <table class="grid">
                    <thead><tr><th>Portal / account</th><th class="num">Amount</th><th>Note</th></tr></thead>
                    <tbody>
                        @forelse ($balances as $line)
                            <tr>
                                <td>{{ $line->name }}</td>
                                <td class="num {{ Money::toPaise($line->amount) < 0 ? 'danger' : '' }}">{{ Money::format($line->amount) }}</td>
                                <td class="muted">{{ $line->note }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="muted">No balances saved for this day.</td></tr>
                        @endforelse
                        <tr class="total"><td>Total</td><td class="num">{{ Money::format($balances_total) }}</td><td></td></tr>
                    </tbody>
                </table>
            </td>
            <td>
                <h2>Customer advance &amp; due</h2>
                <table class="grid">
                    <thead><tr><th>Customer</th><th>Type</th><th class="num">Amount</th><th>Note</th></tr></thead>
                    <tbody>
                        @forelse ($customers as $line)
                            <tr>
                                <td>{{ $line->name }}</td>
                                <td>{{ $line->kind === DailyBalanceKind::Advance ? 'Advance (jama)' : 'Due' }}</td>
                                <td class="num {{ $line->kind === DailyBalanceKind::Due ? 'danger' : '' }}">{{ Money::format($line->amount) }}</td>
                                <td class="muted">{{ $line->note }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="muted">No customer advance or due for this day.</td></tr>
                        @endforelse
                        <tr class="total"><td>Advance</td><td></td><td class="num">{{ Money::format($advance_total) }}</td><td></td></tr>
                        <tr class="total"><td>Due</td><td></td><td class="num">{{ Money::format($due_total) }}</td><td></td></tr>
                    </tbody>
                </table>
            </td>
        </tr>
    </table>
@endsection
