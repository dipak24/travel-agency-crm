@use(App\Support\Money)

<div>
    @if ($lines === [])
        <p>Tick items marked "Included in the price" on the Inclusions &amp; exclusions tab to calculate the cost.</p>
    @else
        <div style="overflow-x: auto">
            <table style="width: 100%; border-collapse: collapse; font-variant-numeric: tabular-nums">
                <thead>
                    <tr style="border-bottom: 1px solid rgba(128, 128, 128, 0.3)">
                        <th style="text-align: start; padding: 0.5rem">Item</th>
                        <th style="text-align: end; padding: 0.5rem">Unit price</th>
                        <th style="text-align: start; padding: 0.5rem">Costing unit</th>
                        <th style="text-align: end; padding: 0.5rem">Quantity</th>
                        <th style="text-align: end; padding: 0.5rem">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($lines as $line)
                        <tr style="border-bottom: 1px solid rgba(128, 128, 128, 0.15)">
                            <td style="padding: 0.5rem">{{ $line['title'] }}</td>
                            <td style="text-align: end; padding: 0.5rem">{{ Money::format($line['unit_price'], $currency) }}</td>
                            <td style="padding: 0.5rem">{{ $line['pricing_unit']->getLabel() }}</td>
                            <td style="text-align: end; padding: 0.5rem">{{ $line['quantity'] }}</td>
                            <td style="text-align: end; padding: 0.5rem">{{ Money::format($line['total'], $currency) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    <dl style="display: grid; grid-template-columns: 1fr auto; gap: 0.5rem; margin-top: 1rem; padding: 0 0.5rem">
        <dt>Total estimated trip cost</dt>
        <dd style="text-align: end">{{ Money::format($total, $currency) }}</dd>
        <dt style="font-weight: 600">Actual base cost per person</dt>
        <dd style="text-align: end; font-weight: 600">{{ Money::format($total, $currency) }}</dd>
    </dl>
</div>
