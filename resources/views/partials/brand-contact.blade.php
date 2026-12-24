@inject('brand', 'App\Support\Branding')
@if($brand->supportEmail())<p>Pomoc: <a class="font-medium text-clinic-700 underline" href="mailto:{{ $brand->supportEmail() }}">{{ $brand->supportEmail() }}</a></p>@endif
@if($brand->poweredBy())<p>{{ $brand->poweredBy() }}</p>@endif
