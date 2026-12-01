@props(['value' => null, 'disabled' => false])

@php
    // Shown as "1.500.000" / "1.666,67"; x-rupiah keeps it formatted while
    // typing and the form submits a plain number (resources/js/rupiah.js).
    $display = (string) ($value ?? '');
    $number = \App\Http\Middleware\NormalizeRupiahInput::normalize($display);

    if ($display !== '' && is_numeric($number)) {
        $rounded = round((float) $number, 2);
        $display = number_format($rounded, fmod($rounded, 1) == 0 ? 0 : 2, ',', '.');
    }
@endphp

<input type="text" inputmode="numeric" autocomplete="off" x-rupiah value="{{ $display }}" @disabled($disabled) {{ $attributes->merge(['class' => 'border-gray-300 focus:border-indigo-500 focus:ring-indigo-500 rounded-md shadow-sm']) }}>
