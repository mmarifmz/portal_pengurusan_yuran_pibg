<img
    src="{{ \App\Models\SiteSetting::schoolLogoUrl() }}"
    alt="{{ \App\Models\SiteSetting::schoolName() }} logo"
    {{ $attributes->merge(['class' => 'h-9 w-auto']) }}
/>
