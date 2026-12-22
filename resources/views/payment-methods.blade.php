<fieldset>
    <legend>{{ __('epay::messages.choose_payment_method') }}</legend>
    @foreach($methods as $method)
        <label>
            <input type="radio" name="payment_method" value="{{ $method['key'] }}" @checked($loop->first)>
            @if($method['logo'])
                <img src="{{ $method['logo'] }}" alt="">
            @endif
            {{ $method['label'] }}
            @if(!$method['verified']) <small>{{ __('epay::messages.unverified') }}</small>@endif
        </label>
    @endforeach
</fieldset>
