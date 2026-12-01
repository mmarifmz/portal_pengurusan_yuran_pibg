<?php

namespace App\Http\Controllers;

use App\Models\SiteSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\View\View;

class PortalSeoSettingsController extends Controller
{
    public function index(): View
    {
        return view('system.portal-seo', [
            'settings' => SiteSetting::getMany($this->defaultSettings()),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'school_name' => ['required', 'string', 'max:160'],
            'school_contact_email' => ['nullable', 'email', 'max:255'],
            'school_contact_phone' => ['nullable', 'string', 'max:40'],
            'seo_site_title' => ['required', 'string', 'max:160'],
            'seo_description' => ['required', 'string', 'max:500'],
            'seo_keywords' => ['required', 'string', 'max:600'],
            'seo_og_site_name' => ['required', 'string', 'max:160'],
            'school_logo_url' => ['nullable', 'string', 'max:400'],
            'school_logo_file' => ['nullable', 'image', 'max:2048'],
            'order_id_shortform' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z0-9]{3}$/'],
            'social_tag_label_b40' => ['nullable', 'string', 'max:30'],
            'social_tag_label_kwap' => ['nullable', 'string', 'max:30'],
            'social_tag_label_rmt' => ['nullable', 'string', 'max:30'],
        ]);

        $schoolLogoUrl = trim((string) ($validated['school_logo_url'] ?? ''));

        if ($request->hasFile('school_logo_file')) {
            $path = $request->file('school_logo_file')->store('branding', 'public');
            $schoolLogoUrl = asset('storage/'.$path);
        }

        if ($schoolLogoUrl === '') {
            $schoolLogoUrl = SiteSetting::schoolLogoUrl();
        }

        SiteSetting::setMany([
            'school_name' => trim((string) $validated['school_name']),
            'school_contact_email' => trim((string) ($validated['school_contact_email'] ?? '')),
            'school_contact_phone' => trim((string) ($validated['school_contact_phone'] ?? '')),
            'seo_site_title' => trim((string) $validated['seo_site_title']),
            'seo_description' => trim((string) $validated['seo_description']),
            'seo_keywords' => trim((string) $validated['seo_keywords']),
            'seo_og_site_name' => trim((string) $validated['seo_og_site_name']),
            'seo_favicon_url' => $schoolLogoUrl,
            'school_logo_url' => $schoolLogoUrl,
            'order_id_shortform' => strtoupper((string) $validated['order_id_shortform']),
            'social_tag_label_b40' => $this->sanitizeSocialTagLabel($validated['social_tag_label_b40'] ?? null),
            'social_tag_label_kwap' => $this->sanitizeSocialTagLabel($validated['social_tag_label_kwap'] ?? null),
            'social_tag_label_rmt' => $this->sanitizeSocialTagLabel($validated['social_tag_label_rmt'] ?? null),
        ]);

        $this->syncPwaLogo($schoolLogoUrl);

        return redirect()
            ->route('system.portal-seo.index')
            ->with('status', 'Portal branding and SEO settings updated successfully.');
    }

    /**
     * @return array<string, string>
     */
    private function defaultSettings(): array
    {
        return [
            'school_name' => SiteSetting::schoolName(),
            'school_contact_email' => '',
            'school_contact_phone' => '',
            'seo_site_title' => SiteSetting::portalName(),
            'seo_description' => 'Portal semakan dan pembayaran sumbangan PIBG '.SiteSetting::schoolName().'.',
            'seo_keywords' => 'Portal Sumbangan PIBG, '.SiteSetting::schoolName().', semakan sumbangan, pembayaran PIBG, portal ibu bapa',
            'seo_og_site_name' => SiteSetting::portalName(),
            'seo_favicon_url' => SiteSetting::faviconUrl(),
            'school_logo_url' => SiteSetting::schoolLogoUrl(),
            'order_id_shortform' => 'PBG',
            'social_tag_label_b40' => 'B40',
            'social_tag_label_kwap' => 'KWAP',
            'social_tag_label_rmt' => 'RMT',
        ];
    }

    private function sanitizeSocialTagLabel(mixed $value): string
    {
        $label = trim((string) $value);

        return $label === '' ? '' : mb_strtoupper($label);
    }

    private function syncPwaLogo(string $schoolLogoUrl): void
    {
        $manifestPath = public_path('manifest.json');

        if (! File::exists($manifestPath)) {
            return;
        }

        $manifestData = json_decode((string) File::get($manifestPath), true);

        if (! is_array($manifestData)) {
            return;
        }

        $logoSrc = trim($schoolLogoUrl) !== '' ? $schoolLogoUrl : asset('logo.png');

        $manifestData['icons'] = [[
            'src' => $logoSrc,
            'sizes' => '512x512',
            'type' => str_ends_with(strtolower($logoSrc), '.svg') ? 'image/svg+xml' : 'image/png',
        ]];
        $manifestData['name'] = SiteSetting::portalName();
        $manifestData['short_name'] = 'Portal PIBG';
        $manifestData['description'] = 'Portal semakan dan pembayaran sumbangan PIBG '.SiteSetting::schoolName().'.';

        File::put(
            $manifestPath,
            json_encode($manifestData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
    }
}
