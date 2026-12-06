@extends('pdf.layout')
@php use App\Support\Money; @endphp

@section('title', 'Daily balance')
@section('subtitle', 'Opening balance on '.$day->format('d-m-Y'))

@section('content')
    <table class="stats">
        <tr>
            <td><div class="muted">Portal &amp; account balances</div><div class="value">{{ Money::format($balances_total) }}</div><div class="muted">{{ $balances->count() }} lines</div></td>
            <td><div class="muted">Customer pending</div><div class="value danger">{{ Money::format($pending_total) }}</div><div class="muted">{{ $pending->count() }} customers</div></td>
            <td><div class="muted">Grand total</div><div class="value">{{ Money::format($grand_total) }}</div><div class="muted">Balances + pending</div></td>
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
                <h2>Customer pending (start of day)</h2>
                <table class="grid">
                    <thead><tr><th>Customer</th><th class="num">Entries</th><th class="num">Outstanding</th></tr></thead>
                    <tbody>
                        @forelse ($pending as $row)
                            <tr>
                                <td>{{ $row['name'] }} <span class="muted">{{ $row['mobile'] }}</span></td>
                                <td class="num">{{ $row['entries'] }}</td>
                                <td class="num danger">{{ Money::format($row['outstanding']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="muted">No customer owed money at the start of this day.</td></tr>
                        @endforelse
                        <tr class="total"><td>Total</td><td></td><td class="num">{{ Money::format($pending_total) }}</td></tr>
                    </tbody>
                </table>
            </td>
        </tr>
    </table>
@endsection
