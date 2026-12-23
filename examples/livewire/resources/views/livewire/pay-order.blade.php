<div>
    @if ($form)
        {{-- Some providers, such as eSewa, are opened by posting a form. Alpine comes with Livewire. --}}
        <form method="post" action="{{ $form['url'] }}" x-data x-init="$el.submit()" wire:key="provider-form">
            @foreach ($form['fields'] as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <button>Continue to payment</button>
        </form>
    @else
        <form wire:submit="pay">
            <fieldset>
                <legend>Pay with</legend>
                @foreach ($methods as $option)
                    <label wire:key="{{ $option['key'] }}">
                        <input type="radio" wire:model="method" value="{{ $option['key'] }}"> {{ $option['label'] }}
                    </label>
                @endforeach
            </fieldset>
            @error('method') <p role="alert">{{ $message }}</p> @enderror
            <button wire:loading.attr="disabled">Pay</button>
        </form>
    @endif
</div>
