<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Print Barcodes ({{ count($barcodes) }} items)</title>
    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 20px;
            background: #f5f5f5;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            padding: 15px 20px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .header h1 {
            margin: 0;
            font-size: 18px;
            color: #333;
        }

        .header-actions {
            display: flex;
            gap: 10px;
        }

        .print-button {
            padding: 10px 20px;
            background: #3b82f6;
            color: white;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 14px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .print-button:hover {
            background: #2563eb;
        }

        .close-button {
            padding: 10px 20px;
            background: #6b7280;
            color: white;
            border: none;
            border-radius: 5px;
            cursor: pointer;
            font-size: 14px;
        }

        .close-button:hover {
            background: #4b5563;
        }

        .barcode-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 10px;
            background: white;
            padding: 20px;
            border-radius: 8px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .barcode-label {
            width: 2.5in;
            height: 1in;
            background: white;
            border: 1px solid #ccc;
            padding: 0.06in 0.1in;
            text-align: center;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
        }

        .product-name {
            font-size: 8pt;
            font-weight: bold;
            margin-bottom: 2px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            width: 100%;
        }

        .product-sku {
            font-size: 7pt;
            color: #666;
            margin-bottom: 1px;
        }

        /* The text keeps its height; the bars take what is left of the 1in. */
        .product-name, .product-sku, .barcode-number, .barcode-type, .fallback-note {
            flex-shrink: 0;
        }

        .barcode-container {
            flex: 1 1 0;
            min-height: 0;
            width: 100%;
            margin: 1px 0;
            display: flex;
            justify-content: center;
        }

        .barcode-container svg {
            max-width: 100%;
            height: 100%;
        }

        .barcode-number {
            font-size: 8pt;
            font-weight: bold;
            margin-top: 2px;
        }

        .type-picker {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: #374151;
        }

        .type-picker select {
            padding: 6px 8px;
            border: 1px solid #d1d5db;
            border-radius: 5px;
            font-size: 13px;
            background: white;
        }

        .type-picker button {
            padding: 6px 12px;
            border: 1px solid #d1d5db;
            border-radius: 5px;
            background: white;
            cursor: pointer;
            font-size: 13px;
        }

        .barcode-type {
            font-size: 6pt;
            color: #666;
            margin-top: 1px;
        }

        .fallback-note {
            font-size: 6pt;
            color: #b45309;
        }

        .empty-message {
            text-align: center;
            padding: 40px;
            color: #666;
        }

        /* Last, so these win over the screen rules above. */
        @media print {
            @page {
                size: letter;
                margin: 0.5in;
            }
            body {
                margin: 0;
                padding: 0;
            }
            .no-print {
                display: none !important;
            }
            .barcode-grid {
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <div class="header no-print">
        <h1>Print {{ count($barcodes) }} Barcode{{ count($barcodes) > 1 ? 's' : '' }}</h1>
        <div class="header-actions">
            <form method="GET" action="{{ route('products.barcode.bulk-print') }}" class="type-picker no-print">
        <input type="hidden" name="ids" value="{{ $ids }}">
        <label for="barcode-type">Barcode type</label>
        <select id="barcode-type" name="type">
            <option value="auto" @selected($selectedType === 'auto')>Product default</option>
            @foreach($types as $option)
                <option value="{{ $option->value }}" @selected($selectedType === $option->value)>{{ $option->label() }}</option>
            @endforeach
        </select>
        <button type="submit">Apply</button>
    </form>
            <button id="bulk-print-btn" class="print-button">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z" />
                </svg>
                Print All
            </button>
            <button id="bulk-close-btn" class="close-button">Close</button>
        </div>
    </div>

    @if(count($barcodes) > 0)
        <div class="barcode-grid">
            @foreach($barcodes as $item)
                <div class="barcode-label">
                    <div class="product-name" title="{{ $item['product']->name }}">{{ $item['product']->name }}</div>
                    <div class="product-sku">SKU: {{ $item['product']->sku }}</div>
                    <div class="barcode-container">
                        {!! $item['barcode'] !!}
                    </div>
                    <div class="barcode-number">{{ $item['code'] }}</div>
                    <div class="barcode-type">{{ $item['type']->label() }}</div>
                    @if($item['fallback'])
                        <div class="fallback-note no-print" title="This value is not valid for the chosen type">Kept {{ $item['type']->label() }}</div>
                    @endif
                </div>
            @endforeach
        </div>
    @else
        <div class="empty-message">
            <p>No barcodes to print. Please select products with barcodes or SKUs.</p>
        </div>
    @endif

    <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        document.getElementById('bulk-print-btn')?.addEventListener('click', function () {
            window.print();
        });
        document.getElementById('bulk-close-btn')?.addEventListener('click', function () {
            window.close();
        });
    </script>
</body>
</html>
