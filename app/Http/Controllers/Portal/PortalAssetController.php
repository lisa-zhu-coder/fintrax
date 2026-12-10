<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PortalAssetController extends Controller
{
    public function sw(): BinaryFileResponse
    {
        return $this->file('sw.js', 'application/javascript; charset=UTF-8', [
            'Service-Worker-Allowed' => '/mi/',
        ]);
    }

    public function manifest(): BinaryFileResponse
    {
        return $this->file('manifest.webmanifest', 'application/manifest+json');
    }

    public function offline(): BinaryFileResponse
    {
        return $this->file('offline.html', 'text/html; charset=UTF-8');
    }

    public function css(): BinaryFileResponse
    {
        return $this->file('css/portal.css', 'text/css; charset=UTF-8');
    }

    public function icon192(): BinaryFileResponse
    {
        return $this->file('icons/icon-192.svg', 'image/svg+xml');
    }

    public function icon512(): BinaryFileResponse
    {
        return $this->file('icons/icon-512.svg', 'image/svg+xml');
    }

    public function icon192Png(): BinaryFileResponse
    {
        return $this->file('icons/icon-192.png', 'image/png');
    }

    public function icon512Png(): BinaryFileResponse
    {
        return $this->file('icons/icon-512.png', 'image/png');
    }

    public function iconMaskable512(): BinaryFileResponse
    {
        return $this->file('icons/icon-maskable-512.png', 'image/png');
    }

    public function favicon32(): BinaryFileResponse
    {
        return $this->file('icons/favicon-32.png', 'image/png');
    }

    public function appleTouch(): BinaryFileResponse
    {
        return $this->file('apple-touch-icon.png', 'image/png');
    }

    private function file(string $relative, string $type, array $headers = []): BinaryFileResponse
    {
        $path = public_path('portal-assets/'.$relative);
        abort_unless(is_file($path), 404);

        return response()->file($path, array_merge([
            'Content-Type' => $type,
            // iOS y Android descartan el icono de instalación si no pueden guardarlo.
            'Cache-Control' => str_starts_with($type, 'image/') ? 'public, max-age=86400' : 'no-cache',
        ], $headers));
    }
}
