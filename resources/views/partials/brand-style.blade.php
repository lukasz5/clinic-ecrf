@inject('brand', 'App\Support\Branding')
@if($brand->styles() !== '')
    {{-- Built only from validated hex colours, so there is nothing to escape. --}}
    <style>{!! $brand->styles() !!}</style>
@endif
