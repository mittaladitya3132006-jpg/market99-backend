<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\File;

/**
 * Serves version listings for the installer .exe files that already live
 * under public/print-service/ and public/pos-setup/ (same folders the
 * existing hardcoded frontend URLs point at). Add every new release as a
 * file in that folder — no code change needed here.
 *
 * Filenames must follow: "M99 Print Service Setup 1.0.4.exe" /
 * "M99 POS Setup 1.0.0.exe" so the version can be parsed out.
 */
class DownloadVersionController extends Controller
{
    private const DIRECTORIES = [
        'print-service' => [
            'folder'  => 'print-service/releases', 
            'pattern' => '/^M99 Print Service Setup (\d+\.\d+\.\d+)\.exe$/i',
        ],
        'pos-setup' => [
            'folder'  => 'pos-setup',
            'pattern' => '/^M99 POS Setup (\d+\.\d+\.\d+)\.exe$/i',
        ],
    ];

    public function printServiceVersions(): JsonResponse
    {
        return $this->listVersions('print-service');
    }

    public function posSetupVersions(): JsonResponse
    {
        return $this->listVersions('pos-setup');
    }

    private function listVersions(string $key): JsonResponse
    {
        $config  = self::DIRECTORIES[$key];
        $dirPath = public_path($config['folder']);
        $baseUrl = rtrim(config('app.url'), '/');

        if (!File::isDirectory($dirPath)) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $data = [];

        foreach (File::files($dirPath) as $file) {
            $filename = $file->getFilename();

            if (!preg_match($config['pattern'], $filename, $matches)) {
                continue; // skip anything that isn't a recognised setup .exe
            }

            $data[] = [
                'version'     => $matches[1],
                'file_name'   => $filename,
                'url'         => "{$baseUrl}/{$config['folder']}/{$filename}",
                'released_at' => date('Y-m-d', $file->getMTime()),
            ];
        }

        usort($data, fn ($a, $b) => version_compare($b['version'], $a['version']));

        return response()->json(['success' => true, 'data' => $data]);
    }
}