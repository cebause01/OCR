<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

class OcrController extends Controller
{
    private array $ocrCache = [];

    public function index()
    {
        return view('ocr', ['info' => null, 'raw_text' => null, 'docType' => null]);
    }

    public function process(Request $request)
    {
        // Set PHP limits for file uploads
        ini_set('upload_max_filesize', '10M');
        ini_set('post_max_size', '10M');
        ini_set('memory_limit', '256M');
        
        Log::info('Processing request', [
            'has_file' => $request->hasFile('image'), 
            'all_files' => $request->allFiles(),
            'request_method' => $request->method(),
            'content_type' => $request->header('Content-Type'),
            'content_length' => $request->header('Content-Length'),
            'php_limits' => [
                'upload_max_filesize' => ini_get('upload_max_filesize'),
                'post_max_size' => ini_get('post_max_size'),
                'memory_limit' => ini_get('memory_limit')
            ]
        ]);
        
        try {
            $request->validate([
                'image' => 'required|image|mimes:jpeg,png,jpg,webp|max:10240',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::error('Validation failed', ['errors' => $e->errors(), 'request_data' => $request->all()]);
            return back()->withErrors($e->errors());
        }

        if (!$request->hasFile('image')) {
            Log::error('No image file in request');
            return back()->withErrors(['image' => 'No image file provided']);
        }

        $file = $request->file('image');
        Log::info('File details', [
            'original_name' => $file->getClientOriginalName(),
            'size' => $file->getSize(),
            'mime_type' => $file->getMimeType(),
            'is_valid' => $file->isValid(),
            'error' => $file->getError()
        ]);

        if (!$file->isValid()) {
            Log::error('File upload failed', ['error' => $file->getError()]);
            return back()->withErrors(['image' => 'File upload failed: ' . $file->getErrorMessage()]);
        }

        $path = $file->getRealPath();

        // Preprocess image for better OCR
        $manager = new ImageManager(new Driver());
        $image = $manager->read($path);
        $image->greyscale();
        $image->contrast(35);
        $image->brightness(10);
        $image->sharpen(12);
        $processedPath = storage_path('app/public/processed_' . time() . '.png');
        $image->save($processedPath);

        $croppedPath = $this->cropDocument($processedPath);
        $ocrImagePath = $croppedPath ?? $processedPath;

        // General OCR (text)
        try {
            $easyResult = $this->readImageWithEasyOcr($ocrImagePath, ['en','ms']);
        } catch (\Throwable $e) {
            @unlink($processedPath);
            if ($croppedPath && $croppedPath !== $processedPath) {
                @unlink($croppedPath);
            }
            Log::error('EasyOCR failed', ['error' => $e->getMessage()]);
            return back()->withErrors(['image' => 'OCR processing failed: '.$e->getMessage()]);
        }
        $text = $easyResult['text'] ?? '';
        if ($text === '') { $text = ' '; }

        // Detect document type from global text
        $docType = $this->detectDocumentType($text);
        Log::info('Initial document type detection', ['docType' => $docType, 'text_sample' => substr($text, 0, 200)]);
        
        // If still unknown, probe MRZ region to detect passport
        if ($docType === 'unknown') {
            $pimg = $manager->read($ocrImagePath);
            $pw = $pimg->width();
            $ph = $pimg->height();
            $mrzProbe = $this->ocrCrop($ocrImagePath, 0, (int)($ph*0.78), $pw, (int)($ph*0.24), ['en'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ<0123456789', 6, 6, 1.6);
            $uMrz = mb_strtoupper($mrzProbe);
            if (preg_match('/^P</m', $uMrz) || substr_count($uMrz, '<') > 10) {
                $docType = 'passport';
                Log::info('Passport detected via MRZ probe', ['mrz_sample' => substr($mrzProbe, 0, 100)]);
            }
            // Probe top header area for Driving License keywords
            if ($docType === 'unknown') {
                $hdr = $this->ocrCrop($ocrImagePath, 0, 0, $pw, (int)($ph*0.26), ['en','ms'], null, 6, 6, 1.4);
                $uh = mb_strtoupper($hdr);
                Log::info('Header probe for driving license', ['header_text' => $hdr, 'upper_header' => $uh]);
                if (preg_match('/LESEN\s+MEMANDU|DRIVING\s+LICEN[CS]E|JPJ|LESEN|MEMANDU|DRIVING|LICENSE|LICENCE|LESEN\s+PERMOHONAN|LESEN\s+BAHAGIAN|LESEN\s+JABATAN/', $uh)) {
                    $docType = 'driver_license';
                    Log::info('Driving license detected via header probe');
                }
            }
            
            // Additional fallback: check if it looks like a driving license by checking for common patterns
            if ($docType === 'unknown') {
                $fullText = mb_strtoupper($text);
                if (preg_match('/LESEN|MEMANDU|DRIVING|LICENSE|LICENCE|JPJ/', $fullText) && 
                    (preg_match('/\b\d{6}-\d{2}-\d{4}\b/', $fullText) || preg_match('/\b\d{12}\b/', $fullText))) {
                    $docType = 'driver_license';
                    Log::info('Driving license detected via fallback pattern matching');
                }
            }
        }

        // Targeted OCR for IC number (digits with/without dash)
        $digitsItems = array_filter($easyResult['items'] ?? [], function ($item) {
            return isset($item['text']) && preg_match('/[0-9]/', $item['text']);
        });
        $digitsText = implode(" ", array_map(function ($item) { return $item['text']; }, $digitsItems));

        $rawLines = preg_split('/\r?\n/', $text);
        $lines = array_values(array_filter(array_map('trim', $rawLines), function ($l) { return $l !== ''; }));
        $upperLines = array_map(function ($l) { return mb_strtoupper($l); }, $lines);

        $info = [
            'full_name' => 'Not found',
            'dob' => 'Not found',
            'address' => 'Not found',
            'ic_number' => 'Not found',
            'passport_number' => 'Not found',
        ];

        Log::info('OCR process started');

        // First try region-based extraction depending on type
        $regionInfo = [];
        try {
            if ($docType === 'mykad') {
                $regionInfo = $this->extractFromMyKad($ocrImagePath);
            } elseif ($docType === 'passport') {
                $regionInfo = $this->extractFromPassport($ocrImagePath);
            } elseif ($docType === 'driver_license') {
                Log::info('Starting driver license extraction');
                $regionInfo = $this->extractFromDriverLicense($ocrImagePath);
                Log::info('Driver license extraction completed', ['regionInfo' => $regionInfo]);
            }
        } catch (\Throwable $e) {
            Log::error('Region extraction failed', ['docType' => $docType, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            $regionInfo = [];
        }
        foreach (['full_name','dob','address','ic_number','passport_number'] as $k) {
            if (isset($regionInfo[$k]) && $regionInfo[$k] && $regionInfo[$k] !== 'Not found') {
                $info[$k] = $regionInfo[$k];
            }
        }

        Log::info('Document type determined', ['docType' => $docType]);


        // 1) IC number and DOB from IC (fallback/global)
        $icNumber = '';
        if ($docType !== 'passport' && ($info['dob'] === 'Not found' || $info['ic_number'] === 'Not found')) {
            $normalized = $this->normalizeIcFromText($digitsText ?? '');
            if (!$normalized) {
                foreach ($lines as $l) { if ($normalized = $this->normalizeIcFromText($l)) break; }
            }
            $icNumber = $normalized ?? '';
            if ($icNumber !== '') {
                $info['ic_number'] = $icNumber;
                $yy = substr($icNumber, 0, 2);
                $year = ((int)$yy > 30 ? '19' : '20') . $yy; // heuristic 1931-2030
                $month = substr($icNumber, 2, 2);
                $day = substr($icNumber, 4, 2);
                $info['dob'] = $day . '/' . $month . '/' . $year;
            }
        }

        // Helpers
        $isLikelyName = function (string $line): bool {
            $u = mb_strtoupper(trim($line));
            if ($u === '' || strlen($u) < 5) return false;
            if (!preg_match("/^[A-Z' .\-\s]+$/u", $u)) return false;
            if (preg_match('/(MALAYSIA|MYKAD|WARGANEGARA|LELAKI|PEREMPUAN|SAMPLE|KAD PENGENALAN)/', $u)) return false;
            $words = preg_split('/\s+/', $u);
            return count($words) >= 2 && count($words) <= 6;
        };
        $isAddressCue = function (string $u): bool {
            return preg_match('/(ALAMAT|ADDRESS|JALAN|LORONG|TAMAN|NO\s?\d|KAMPUNG|APARTMENT|BLOK|POSKOD|KUALA|SELANGOR|JOHOR|SARAWAK|SABAH|MELAKA|PERAK|PAHANG|PERLIS|KEDAH|NEGERI|WILAYAH|LABUAN|PUTRAJAYA)/', $u) === 1;
        };
        $stopTokens = '/(MALAYSIA|MYKAD|WARGANEGARA|LELAKI|PEREMPUAN|SAMPLE|TARIKH|LAHIR|NAMA|NAME|KAD PENGENALAN)/';

        // 2) Name detection (fallback/global) - skip for passport unless still missing
        if ($docType !== 'passport' && $info['full_name'] === 'Not found') {
            $icIndex = -1;
            foreach ($upperLines as $i => $u) {
                if (preg_match('/\b\d{6}-\d{2}-\d{4}\b/', $u)) { $icIndex = $i; break; }
            }
            if ($icIndex >= 0) {
                for ($i = $icIndex + 1; $i <= min($icIndex + 3, count($lines) - 1); $i++) {
                    if ($isLikelyName($lines[$i])) { $info['full_name'] = trim($lines[$i]); break; }
                }
            }
            if ($info['full_name'] === 'Not found') {
                foreach ($lines as $l) { if ($isLikelyName($l)) { $info['full_name'] = trim($l); break; } }
            }
        }
        // Try to extend multi-line name (skip for passport to avoid label bleed)
        if ($docType !== 'passport' && $info['full_name'] !== 'Not found') {
            $nameLineIdx = array_search($info['full_name'], $lines, true);
            if ($nameLineIdx !== false) {
                $nextIdx = $nameLineIdx + 1;
                if ($nextIdx < count($lines)) {
                    $next = mb_strtoupper($lines[$nextIdx]);
                    if (!preg_match($stopTokens, $next) && $isLikelyName($lines[$nextIdx])) {
                        $info['full_name'] .= ' ' . trim($lines[$nextIdx]);
                    }
                }
            }
        }

        // 3) DOB fallback if printed explicitly
        if ($info['dob'] === 'Not found') {
            foreach ($lines as $idx => $l) {
                if (preg_match('/(DATE OF BIRTH|DOB|BORN|TARIKH LAHIR)[:\s]*([0-3]?\d[\/-][0-1]?\d[\/-](?:19|20)\d{2})/i', $l, $m)) {
                    $info['dob'] = $m[2]; break;
                }
                if (preg_match('/(DATE OF BIRTH|DOB|BORN|TARIKH LAHIR)/i', $l) && isset($lines[$idx+1]) && preg_match('/^[0-3]?\d[\/-][0-1]?\d[\/-](?:19|20)\d{2}$/', trim($lines[$idx+1]))) {
                    $info['dob'] = trim($lines[$idx+1]); break;
                }
            }
        }

        $addressFromLines = $this->collectAddressFromLines($lines, $upperLines, $isAddressCue, $stopTokens);
        if ($addressFromLines !== '') {
            $info['address'] = $addressFromLines;
        }

        $info['full_name'] = trim(preg_replace('/\s+/', ' ', $info['full_name']));
        // Clean passport address to remove leading date if any
        if ($docType === 'passport' && $info['address'] !== 'Not found') {
            $info['address'] = preg_replace('/^\s*([0-3]?\d\s*(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)\s*\d{2,4})\s+/i', '', $info['address']);
            $info['address'] = preg_replace('/^\s*([0-3]?\d[\/-][0-1]?\d[\/-](?:19|20)?\d{2})\s+/i', '', $info['address']);
        }

        // Clean up processed image
        @unlink($processedPath);
        if ($croppedPath && $croppedPath !== $processedPath) {
            @unlink($croppedPath);
        }

        $info['doc_type'] = $docType;
        return view('ocr', ['info' => $info, 'raw_text' => $text, 'docType' => $docType]);
    }

    private function detectDocumentType(string $text): string
    {
        $u = mb_strtoupper($text);
        Log::info('Detecting document type', ['text_sample' => substr($u, 0, 300)]);
        
        if (preg_match('/P<|PASSPORT/', $u)) {
            Log::info('Detected as passport');
            return 'passport';
        }
        if (preg_match('/MYKAD|KAD PENGENALAN|\b\d{6}-\d{2}-\d{4}\b/', $u)) {
            Log::info('Detected as mykad');
            return 'mykad';
        }
        if (preg_match('/LESEN\s+MEMANDU|DRIVING\s+LICEN[CS]E|JPJ|LESEN|MEMANDU|DRIVING|LICENSE|LICENCE|LESEN\s+PERMOHONAN|LESEN\s+BAHAGIAN|LESEN\s+JABATAN/', $u)) {
            Log::info('Detected as driver_license');
            return 'driver_license';
        }
        
        Log::info('Document type unknown');
        return 'unknown';
    }

    private function ocrCrop(string $imagePath, int $x, int $y, int $w, int $h, array $langs = ['en','ms'], ?string $whitelist = null, int $psm = 6, int $pad = 8, float $scale = 1.0): string
    {
        $manager = new ImageManager(new Driver());
        $img = $manager->read($imagePath);
        $imgW = $img->width();
        $imgH = $img->height();

        $left = max(0, min($x - $pad, $imgW - 1));
        $top = max(0, min($y - $pad, $imgH - 1));
        $right = min($imgW - 1, $left + max(10, min($w + 2 * $pad, $imgW - $left)));
        $bottom = min($imgH - 1, $top + max(10, min($h + 2 * $pad, $imgH - $top)));

        $data = $this->readImageWithEasyOcr($imagePath, $langs);
        $texts = [];
        foreach ($data['items'] ?? [] as $item) {
            $il = (float)($item['left'] ?? 0);
            $ir = (float)($item['right'] ?? ($il + ($item['width'] ?? 0)));
            $it = (float)($item['top'] ?? 0);
            $ib = (float)($item['bottom'] ?? ($it + ($item['height'] ?? 0)));
            $overlapX = ($ir >= $left) && ($il <= $right);
            $overlapY = ($ib >= $top) && ($it <= $bottom);
            if (!$overlapX || !$overlapY) {
                continue;
            }
            $text = (string)($item['text'] ?? '');
            if ($whitelist) {
                $text = preg_replace('/[^' . preg_quote($whitelist, '/') . ']/u', '', $text);
            }
            $text = trim($text);
            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return trim(implode("\n", $texts));
    }

    private function getTsvWords(string $imagePath, array $langs = ['en','ms']): array
    {
        $data = $this->readImageWithEasyOcr($imagePath, $langs);
        return $data['items'] ?? [];
    }

    private function groupWordsByLine(array $words): array
    {
        $map = $this->buildWordsByLine($words);
        $lines = [];
        foreach ($map as $key => $items) {
            $texts = array_column($items, 'text');
            $left = min(array_column($items, 'left'));
            $top = min(array_column($items, 'top'));
            $right = max(array_column($items, 'right'));
            $bottom = max(array_column($items, 'bottom'));
            $lines[] = [
                'text' => trim(implode(' ', $texts)),
                'texts' => $texts,
                'bbox' => compact('left','top','right','bottom'),
            ];
        }
        return $lines;
    }

    private function findFirstLabelBox(array $words, array $labels): ?array
    {
        $labelsU = array_map('mb_strtoupper', $labels);
        foreach ($words as $w) {
            $u = mb_strtoupper($w['text']);
            foreach ($labelsU as $lab) {
                if (preg_match('/\b' . preg_quote($lab, '/') . '\b[:]?/u', $u)) {
                    return ['left' => $w['left'], 'top' => $w['top'], 'right' => $w['right'], 'bottom' => $w['bottom']];
                }
            }
        }
        return null;
    }

    private function boxToCropBelow(array $box, int $imgW, int $imgH, float $heightFrac): array
    {
        $x = max(0, $box['left']);
        $y = min($imgH - 1, (int)($box['bottom'] + 4));
        $w = max(10, $imgW - $x - 10);
        $h = max(10, (int)($imgH * $heightFrac));
        return [$x,$y,$w,$h];
    }

    private function boxToCropRight(array $box, int $imgW, int $imgH, float $widthFrac, float $heightFrac): array
    {
        $x = min($imgW - 10, (int)($box['right'] + 6));
        $hPix = max(12, (int)($imgH * $heightFrac));
        $y = max(0, (int)($box['top'] - $hPix * 0.25));
        $w = max(20, (int)($imgW * $widthFrac));
        return [$x,$y,$w,$hPix];
    }

    private function boxToCropRightTight(array $box, int $imgW, int $imgH, float $widthFrac): array
    {
        $labelH = max(12, (int)($box['bottom'] - $box['top']));
        $x = min($imgW - 10, (int)($box['right'] + 6));
        $y = max(0, (int)($box['top'] + (int)($labelH * 0.05))); // start just below label baseline
        $w = max(20, (int)($imgW * $widthFrac));
        $h = min($imgH - $y - 1, max(14, (int)($labelH * 0.6))); // tight height - reduced to avoid capturing text below
        return [$x,$y,$w,$h];
    }

    private function normalizeIcFromText(string $text): ?string
    {
        if (preg_match('/\b\d{6}-\d{2}-\d{4}\b/', $text, $m)) {
            return $m[0];
        }
        if (preg_match('/\b\d{12}\b/', $text, $m)) {
            $raw = $m[0];
            return substr($raw,0,6) . '-' . substr($raw,6,2) . '-' . substr($raw,8,4);
        }
        return null;
    }

    private function extractFromMyKad(string $imagePath): array
    {
        $manager = new ImageManager(new Driver());
        $img = $manager->read($imagePath);
        $w = $img->width();
        $h = $img->height();
        $info = ['full_name' => 'Not found', 'dob' => 'Not found', 'address' => 'Not found', 'ic_number' => 'Not found'];

        // Fixed ROIs tuned for standard MyKad layout (like the provided sample)
        $icTextFixed = $this->ocrCrop($imagePath, (int)($w*0.05), (int)($h*0.18), (int)($w*0.55), (int)($h*0.11), ['en','ms'], '0123456789-', 7);
        if ($normalized = $this->normalizeIcFromText($icTextFixed)) {
            $info['ic_number'] = $normalized;
            $yy = substr($info['ic_number'], 0, 2); $year = ((int)$yy > 30 ? '19' : '20') . $yy; $month = substr($info['ic_number'], 2, 2); $day = substr($info['ic_number'], 4, 2);
            $info['dob'] = $day . '/' . $month . '/' . $year;
        }

        $nameFixedTop = (int)($h*0.50);
        $nameFixedHeight = (int)($h*0.10);
        $nameFixed = $this->ocrCrop($imagePath, (int)($w*0.05), $nameFixedTop, (int)($w*0.60), $nameFixedHeight, ['en','ms'], null, 7);
        $nameFixed = trim(preg_replace('/^(NAMA|NAME)[:\s]*/i', '', $nameFixed));
        if ($nameFixed !== '') {
            $firstLine = trim(strtok($nameFixed, "\n"));
            $info['full_name'] = preg_replace('/\s+/', ' ', $firstLine);
        }

		// Place address ROI clearly below the name area with extra margin
		$addrTop = $nameFixedTop + $nameFixedHeight + (int)($h*0.06); // ~6% margin below name
		$addrTop = max($addrTop, (int)($h*0.70)); // ensure sufficiently low
        $addrFixed = $this->ocrCrop($imagePath, (int)($w*0.05), $addrTop, (int)($w*0.62), (int)($h*0.28), ['en','ms'], null, 6);
		$addrFixed = trim(preg_replace('/^(ALAMAT|ADDRESS)[:\s]*/i', '', $addrFixed));
		if ($addrFixed !== '') {
			$linesAddr = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $addrFixed))));
			$linesAddr = array_values(array_filter($linesAddr, function ($l) {
				$u = mb_strtoupper($l);
				return !preg_match('/(WARGANEGARA|LELAKI|MYKAD|MALAYSIA)/', $u);
			}));
			// Try to peel off one or two name-like lines from address if present
			$pickName = function(string $line): bool {
				$u = mb_strtoupper($line);
				if ($u === '' || preg_match('/\d/', $u)) return false;
				if (preg_match('/(JALAN|JLN|LORONG|TAMAN|NO\s|BANDAR|KAMPUNG|POSKOD|KUCHING|SABAH|SARAWAK|SELANGOR|MALAYSIA)/', $u)) return false;
				$words = preg_split('/\s+/', $u);
				return count($words) >= 2 && count($words) <= 4;
			};
			$promoted = [];
			for ($k = 0; $k < 2; $k++) {
				if (!isset($linesAddr[0])) break;
				$first = $linesAddr[0];
				if ($pickName($first)) {
					$promoted[] = preg_replace('/\s+/', ' ', $first);
					array_shift($linesAddr);
				} else {
					break;
				}
			}
			if (!empty($promoted)) {
				$joined = trim(implode(' ', $promoted));
				$weak = ($info['full_name'] === 'Not found') || (mb_strlen($info['full_name']) < 6);
				$sim = 0; similar_text(mb_strtoupper($info['full_name']), mb_strtoupper($joined), $sim);
				if ($weak || $sim >= 40) { $info['full_name'] = $joined; }
			}
			$info['address'] = implode("\n", $linesAddr);
		}

        // Try dynamic TSV-based labels first (if fixed ROIs didn't fill fields)
        $words = $this->getTsvWords($imagePath, ['en','ms']);
        $lines = $this->groupWordsByLine($words);
        if (!empty($words)) {
            // Find IC on any line
            $icLineBox = null; $icValue = null;
            foreach ($lines as $line) {
                if ($icVal = $this->normalizeIcFromText($line['text'])) {
                    $icValue = $icVal;
                    $icLineBox = $line['bbox'];
                    $info['ic_number'] = $icValue;
                    $yy = substr($icValue, 0, 2); $year = ((int)$yy > 30 ? '19' : '20') . $yy; $month = substr($icValue, 2, 2); $day = substr($icValue, 4, 2);
                    $info['dob'] = $day . '/' . $month . '/' . $year;
                    break;
                }
            }
            // Name ROI: below NAMA/NAME label
            $nameLabel = $this->findFirstLabelBox($words, ['NAMA','NAME']);
            if ($nameLabel && $info['full_name'] === 'Not found') {
                list($cx,$cy,$cw,$ch) = $this->boxToCropBelow($nameLabel, $w, $h, 0.14);
                $nameText = $this->ocrCrop($imagePath, $cx, $cy, $cw, $ch, ['en','ms'], null, 6);
                $nameText = trim(preg_replace('/^(NAMA|NAME)[:\s]*/i', '', $nameText));
                if ($nameText !== '') {
                    $parts = array_filter(array_map('trim', preg_split('/\r?\n/', $nameText)));
                    $info['full_name'] = trim(implode(' ', array_slice($parts, 0, 2)));
                }
            }
            // If no label, base name box on IC line position
            if ($info['full_name'] === 'Not found' && $icLineBox) {
                $nx = max(0, (int)($w * 0.12));
                $ny = min($h - 1, (int)($icLineBox['bottom'] + ($h * 0.04)));
                $nw = (int)($w * 0.70);
                $nh = (int)($h * 0.12);
                $nameText = $this->ocrCrop($imagePath, $nx, $ny, $nw, $nh, ['en','ms'], null, 6);
                $nameText = trim($nameText);
                if ($nameText !== '') {
                    $firstLine = trim(strtok($nameText, "\n"));
                    $info['full_name'] = preg_replace('/\s+/', ' ', $firstLine);
                }
            }
            // Address ROI: below ALAMAT/ADDRESS label
            $addrLabel = $this->findFirstLabelBox($words, ['ALAMAT','ADDRESS']);
            if ($addrLabel && $info['address'] === 'Not found') {
                list($cx,$cy,$cw,$ch) = $this->boxToCropBelow($addrLabel, $w, $h, 0.28);
                $addrText = $this->ocrCrop($imagePath, $cx, $cy, $cw, $ch, ['en','ms'], null, 6);
                $addrText = trim(preg_replace('/^(ALAMAT|ADDRESS)[:\s]*/i', '', $addrText));
                if ($addrText !== '') {
                    $linesAddr = array_filter(array_map('trim', preg_split('/\r?\n/', $addrText)));
                    $linesAddr = array_values(array_filter($linesAddr, function ($l) {
                        $u = mb_strtoupper($l);
                        return !preg_match('/(WARGANEGARA|LELAKI|MYKAD|MALAYSIA)/', $u);
                    }));
                    // Remove leading name-like lines and promote to name if appropriate
                    $pickName = function(string $line): bool {
                        $u = mb_strtoupper($line);
                        if ($u === '' || preg_match('/\d/', $u)) return false;
                        if (preg_match('/(JALAN|JLN|LORONG|TAMAN|NO\s|BANDAR|KAMPUNG|POSKOD|KUCHING|SABAH|SARAWAK|SELANGOR|MALAYSIA)/', $u)) return false;
                        $words = preg_split('/\s+/', $u);
                        return count($words) >= 2 && count($words) <= 4;
                    };
                    $promoted = [];
                    for ($k = 0; $k < 2; $k++) {
                        if (!isset($linesAddr[0])) break;
                        $first = $linesAddr[0];
                        if ($pickName($first)) { $promoted[] = preg_replace('/\s+/', ' ', $first); array_shift($linesAddr); } else { break; }
                    }
                    if (!empty($promoted)) {
                        $joined = trim(implode(' ', $promoted));
                        $weak = ($info['full_name'] === 'Not found') || (mb_strlen($info['full_name']) < 6);
                        $sim = 0; similar_text(mb_strtoupper($info['full_name']), mb_strtoupper($joined), $sim);
                        if ($weak || $sim >= 40) { $info['full_name'] = $joined; }
                    }
                    $info['address'] = implode("\n", $linesAddr);
                }
            }
            // If no label, place address below name region heuristically
            if ($info['address'] === 'Not found') {
                $ax = max(0, (int)($w * 0.12));
                $ay = isset($ny) ? min($h - 1, $ny + (int)($h * 0.12) + (int)($h * 0.02)) : (int)($h * 0.62);
                $aw = (int)($w * 0.76);
                $ah = (int)($h * 0.28);
                $addrText = $this->ocrCrop($imagePath, $ax, $ay, $aw, $ah, ['en','ms'], null, 6);
                $addrText = trim($addrText);
                if ($addrText !== '') {
                    $linesAddr = array_filter(array_map('trim', preg_split('/\r?\n/', $addrText)));
                    $linesAddr = array_values(array_filter($linesAddr, function ($l) {
                        $u = mb_strtoupper($l);
                        return !preg_match('/(WARGANEGARA|LELAKI|MYKAD|MALAYSIA)/', $u);
                    }));
                    // Remove leading name-like lines and promote to name if appropriate
                    $pickName = function(string $line): bool {
                        $u = mb_strtoupper($line);
                        if ($u === '' || preg_match('/\d/', $u)) return false;
                        if (preg_match('/(JALAN|JLN|LORONG|TAMAN|NO\s|BANDAR|KAMPUNG|POSKOD|KUCHING|SABAH|SARAWAK|SELANGOR|MALAYSIA)/', $u)) return false;
                        $words = preg_split('/\s+/', $u);
                        return count($words) >= 2 && count($words) <= 4;
                    };
                    $promoted = [];
                    for ($k = 0; $k < 2; $k++) {
                        if (!isset($linesAddr[0])) break;
                        $first = $linesAddr[0];
                        if ($pickName($first)) { $promoted[] = preg_replace('/\s+/', ' ', $first); array_shift($linesAddr); } else { break; }
                    }
                    if (!empty($promoted)) {
                        $joined = trim(implode(' ', $promoted));
                        $weak = ($info['full_name'] === 'Not found') || (mb_strlen($info['full_name']) < 6);
                        $sim = 0; similar_text(mb_strtoupper($info['full_name']), mb_strtoupper($joined), $sim);
                        if ($weak || $sim >= 40) { $info['full_name'] = $joined; }
                    }
                    $info['address'] = implode("\n", $linesAddr);
                }
            }
        }

        // Fallback to heuristic percentage boxes if labels missing
        if ($info['full_name'] === 'Not found' && $info['address'] === 'Not found' && $info['dob'] === 'Not found') {
            $icText = $this->ocrCrop($imagePath, (int)($w*0.18), (int)($h*0.24), (int)($w*0.40), (int)($h*0.12), ['en','ms'], '0123456789-', 7);
            if ($normalized = $this->normalizeIcFromText($icText)) {
                $ic = $normalized;
                $info['ic_number'] = $ic;
                $yy = substr($ic, 0, 2); $year = ((int)$yy > 30 ? '19' : '20') . $yy; $month = substr($ic, 2, 2); $day = substr($ic, 4, 2);
                $info['dob'] = $day . '/' . $month . '/' . $year;
            }
            $nameText = $this->ocrCrop($imagePath, (int)($w*0.20), (int)($h*0.48), (int)($w*0.50), (int)($h*0.14), ['en','ms']);
            $nameText = trim(preg_replace('/^(NAMA|NAME)[:\s]*/i', '', $nameText));
            if ($nameText !== '') {
                $parts = array_filter(array_map('trim', preg_split('/\r?\n/', $nameText)));
                $info['full_name'] = trim(implode(' ', array_slice($parts, 0, 2)));
            }
            $addrText = $this->ocrCrop($imagePath, (int)($w*0.20), (int)($h*0.64), (int)($w*0.55), (int)($h*0.26), ['en','ms']);
            $addrText = trim(preg_replace('/^(ALAMAT|ADDRESS)[:\s]*/i', '', $addrText));
            if ($addrText !== '') {
                $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $addrText)));
                $info['address'] = implode("\n", $lines);
            }
        }

        return $info;
    }

    private function extractFromPassport(string $imagePath): array
    {
        $manager = new ImageManager(new Driver());
        $img = $manager->read($imagePath);
        $w = $img->width();
        $h = $img->height();
        $info = ['full_name' => 'Not found', 'dob' => 'Not found', 'address' => 'Not found', 'passport_number' => 'Not found'];

        // MRZ area near the bottom; use a taller slice and scale up for better accuracy
        $mrz = $this->ocrCrop($imagePath, 0, (int)($h*0.78), $w, (int)($h*0.24), ['en'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ<0123456789', 6, 8, 2.0);
        $mrz = strtoupper($mrz);
        $mrzLines = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $mrz))));
        $mrzName = '';
        if (count($mrzLines) >= 2) {
            $l1 = $mrzLines[0];
            $l2 = $mrzLines[1];
            // Name from line 1: P<ISSCOUNTRYSURNAME<<GIVEN<NAMES
            if (preg_match('/^P<([A-Z]{3})([A-Z<]+)/', $l1, $m)) {
                $nameRaw = $m[2];
                $name = str_replace('<<', ' ', $nameRaw);
                $name = str_replace('<', ' ', $name);
                $name = trim(preg_replace('/\s+/', ' ', $name));
                if ($name !== '') { $mrzName = $this->cleanNameCandidate($name); $info['full_name'] = $mrzName; }
            }
            // Passport number is usually first 9 chars of line 2 followed by a check digit
            if (preg_match('/^([A-Z0-9<]{9})([A-Z0-9])/', $l2, $m)) {
                $rawPass = str_replace('<', '', strtoupper($m[1]));
                $norm = strtr($rawPass, [ 'O' => '0', 'I' => '1', 'L' => '1', 'B' => '8', 'S' => '5', 'Z' => '2' ]);
                if ($norm !== '' && strlen($norm) >= 8) $info['passport_number'] = $norm;
            }
            // Fallback: search anywhere in line 2 after normalization
            if ($info['passport_number'] === 'Not found') {
                $l2n = strtr(str_replace('<','', strtoupper($l2)), [ 'O' => '0', 'I' => '1', 'L' => '1', 'B' => '8', 'S' => '5', 'Z' => '2' ]);
                if (preg_match('/([A-Z][0-9]{7,8})/', $l2n, $mm)) { $info['passport_number'] = $mm[1]; }
            }
            // DOB YYMMDD appears later in line 2
            if (preg_match('/\b(\d{6})\b/', substr($l2, 13, 6), $m)) {
                $yy = substr($m[1], 0, 2); $mm = substr($m[1], 2, 2); $dd = substr($m[1], 4, 2);
                $year = ((int)$yy > 30 ? '19' : '20') . $yy;
                $info['dob'] = $dd . '/' . $mm . '/' . $year;
            }
        }

        // Label-based crops for Name and Passport Number (side-by-side layout)
        $words = $this->getTsvWords($imagePath, ['en']);
        if (!empty($words)) {
            $nameLabel = $this->findFirstLabelBox($words, ['NAME','NAMA']);
            if ($nameLabel && ($info['full_name'] === 'Not found' || mb_strlen($info['full_name']) < 6)) {
                // Crop to the right and slightly below the label to avoid picking the label row
                list($rx,$ry,$rw,$rh) = $this->boxToCropRightBelow($nameLabel, $w, $h, 0.45, 0.10, 0.02);
                $ntext = $this->ocrCrop($imagePath, $rx, $ry, $rw, $rh, 'eng', null, 7, 8, 1.4);
                $ntext = trim(strtok($ntext, "\n"));
                $ntext = $this->cleanNameCandidate($ntext);
                if ($ntext !== '') $info['full_name'] = $ntext;
            }
            // If both MRZ and label name exist, pick the cleaner one
            if ($mrzName !== '' && $info['full_name'] !== 'Not found') {
                $roi = $this->cleanNameCandidate($info['full_name']);
                $mrzClean = $this->cleanNameCandidate($mrzName);
                // Prefer MRZ if it differs only slightly or if ROI ends with a single letter
                $dist = levenshtein(mb_strtoupper($mrzClean), mb_strtoupper($roi));
                $endsSingle = preg_match('/\s[A-Z]$/', $roi);
                if ($dist <= 3 || $endsSingle) {
                    $info['full_name'] = $mrzClean;
                }
                // Domain correction: BEN->BIN if MRZ has BIN
                if (stripos($mrzClean, ' BIN ') !== false && stripos($roi, ' BEN ') !== false) {
                    $info['full_name'] = $mrzClean;
                }
            }
            $passLabel = $this->findFirstLabelBox($words, ['PASSPORT', 'PASPORT']);
            if ($passLabel && $info['passport_number'] === 'Not found') {
                list($rx,$ry,$rw,$rh) = $this->boxToCropRight($passLabel, $w, $h, 0.30, 0.12);
                $ptext = $this->ocrCrop($imagePath, $rx, $ry, $rw, $rh, ['en'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 7, 8, 1.4);
                $ptext = strtoupper(preg_replace('/\s+/', '', $ptext));
                $ptext = preg_replace('/[^A-Z0-9]/', '', $ptext);
                $ptext = strtr($ptext, [ 'O' => '0', 'I' => '1', 'L' => '1', 'B' => '8', 'S' => '5', 'Z' => '2' ]);
                if (preg_match('/[A-Z][0-9]{7,8}/', $ptext, $m)) { $info['passport_number'] = $m[0]; }
            }

            // Place of Birth (Tempat Lahir) -> map to address field
            $wordsByLine = $this->buildWordsByLine($words);
            $pobTxt = $this->extractRightTextSameLine($wordsByLine, [ ['TEMPAT','LAHIR'], ['PLACE','OF','BIRTH'] ]);
            if ($pobTxt) {
                $pob = trim($pobTxt);
                $pob = preg_replace('/[^A-Z\s,\-]/i', '', $pob);
                $pob = trim(preg_replace('/\s+/', ' ', $pob));
                // Remove common unwanted text that might bleed from other fields
                $pob = preg_replace('/\b(JANTINA|GENDER|SEX|LELAKI|PEREMPUAN|MALE|FEMALE)\b.*$/i', '', $pob);
                $pob = preg_replace('/\b(SO|S\/O|SON OF|ANAK)\b.*$/i', '', $pob);
                $pob = preg_replace('/\b(TEMPAT|LAHIR|PLACE|OF|BIRTH)[:\s]*/i', '', $pob); // Remove label text
                $pob = trim($pob);
                // If looks like a date, discard
                if (!preg_match('/\b(\d{1,2}\s*(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\b/i', $pob)) {
                    $info['address'] = $pob;
                }
            } else {
                // Fallback tight crop (even smaller) if same-line extraction failed
                $lines = $this->groupWordsByLine($words);
                foreach ($lines as $ln) {
                    $u = mb_strtoupper($ln['text']);
                    if (preg_match('/TEMPAT\s+LAHIR|PLACE\s+OF\s+BIRTH/', $u)) {
                        $box = $ln['bbox'];
                        list($rx,$ry,$rw,$rh) = $this->boxToCropRightTight($box, $w, $h, 0.08); // Further reduced from 0.12 to 0.08
                        // Add extra margin below the label
                        $ry = $ry + 20; // Move down 20 pixels to avoid the label
                        $pob = $this->ocrCrop($imagePath, $rx, $ry, $rw, $rh, ['en','ms'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ,-', 7, 4, 1.0);
                        $pob = trim(strtok(trim($pob), "\n"));
                        $pob = preg_replace('/[^A-Z\s,\-]/i', '', $pob);
                        $pob = trim(preg_replace('/\s+/', ' ', $pob));
                        // Remove common unwanted text that might bleed from other fields
                        $pob = preg_replace('/\b(JANTINA|GENDER|SEX|LELAKI|PEREMPUAN|MALE|FEMALE)\b.*$/i', '', $pob);
                        $pob = preg_replace('/\b(TEMPAT|LAHIR|PLACE|OF|BIRTH)[:\s]*/i', '', $pob); // Remove label text
                        $pob = preg_replace('/\b(SO|S\/O|SON OF|ANAK)\b.*$/i', '', $pob);
                        $pob = trim($pob);
                        if ($pob !== '' && !preg_match('/\b(\d{1,2}\s*(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\b/i', $pob)) { $info['address'] = $pob; }
                        break;
                    }
                }
            }
        }

        // Additional fallback: use fixed ROI for passport address if still not found
        if ($info['address'] === 'Not found') {
            // Use a fixed ROI positioned to capture only the place of birth content
            // Based on typical passport layout, this should be in the lower-middle area
            $ax = (int)($w * 0.45); // Start from middle-right
            $ay = (int)($h * 0.60); // Lower area of passport (moved down from 0.50)
            $aw = (int)($w * 0.50); // Half width
            $ah = (int)($h * 0.12); // Smaller height to be more precise
            $addrText = $this->ocrCrop($imagePath, $ax, $ay, $aw, $ah, ['en','ms'], null, 6);
            $addrText = trim(preg_replace('/\b(TEMPAT|LAHIR|PLACE|OF|BIRTH)[:\s]*/i', '', $addrText));
            $addrText = preg_replace('/[^A-Z\s,\-]/i', '', $addrText);
            $addrText = trim(preg_replace('/\s+/', ' ', $addrText));
            if ($addrText !== '' && !preg_match('/\b(\d{1,2}\s*(JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)|\d{1,2}[\/\-]\d{1,2}[\/\-]\d{2,4})\b/i', $addrText)) {
                $info['address'] = $addrText;
            }
        }

        // Optional: try label-based detection if MRZ failed (rare)
        $words = $this->getTsvWords($imagePath, ['en']);
        $labelBox = null;
        foreach ($words as $wrd) {
            $u = mb_strtoupper($wrd['text']);
            if (!$labelBox && preg_match('/^(PASSPORT|PASSPORT NO|NO\. PASPORT|NO\. PASSPORT)/', $u)) {
                $labelBox = ['left' => $wrd['left'], 'top' => $wrd['top'], 'right' => $wrd['left'] + $wrd['width'], 'bottom' => $wrd['top'] + $wrd['height']];
                $rx = min($w - 1, $labelBox['right'] + (int)($w*0.02));
                $ry = max(0, $labelBox['top'] - (int)($h*0.02));
                $rw = (int)($w*0.40);
                $rh = (int)($h*0.12);
                $ptext = $this->ocrCrop($imagePath, $rx, $ry, $rw, $rh, ['en'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 7, 8, 1.6);
                $ptext = strtoupper(preg_replace('/\s+/', '', $ptext));
                $ptext = preg_replace('/[^A-Z0-9]/', '', $ptext);
                if ($ptext !== '' && $info['passport_number'] === 'Not found') {
                    $ptext = strtr($ptext, [ 'O' => '0', 'I' => '1', 'L' => '1', 'B' => '8', 'S' => '5', 'Z' => '2' ]);
                    if (preg_match('/[A-Z][0-9]{7,8}/', $ptext, $m)) { $info['passport_number'] = $m[0]; }
                }
            }
        }

        // Fixed top-right fallback area (Malaysian passport layout)
        if ($info['passport_number'] === 'Not found') {
            $fx = (int)($w*0.72); $fy = (int)($h*0.06); $fw = (int)($w*0.24); $fh = (int)($h*0.12);
            $ptext = $this->ocrCrop($imagePath, $fx, $fy, $fw, $fh, ['en'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 7, 8, 1.6);
            $ptext = strtoupper(preg_replace('/\s+/', '', $ptext));
            $ptext = preg_replace('/[^A-Z0-9]/', '', $ptext);
            $ptext = strtr($ptext, [ 'O' => '0', 'I' => '1', 'L' => '1', 'B' => '8', 'S' => '5', 'Z' => '2' ]);
            if (preg_match('/[A-Z][0-9]{7,8}/', $ptext, $m)) { $info['passport_number'] = $m[0]; }
        }

        return $info;
    }

    private function extractFromDriverLicense(string $imagePath): array
    {
        Log::info('Starting driving license extraction');
        $manager = new ImageManager(new Driver());
        $img = $manager->read($imagePath);
        $w = $img->width();
        $h = $img->height();
        $info = ['full_name' => 'Not found', 'dob' => 'Not found', 'address' => 'Not found', 'ic_number' => 'Not found'];
        Log::info('Image dimensions', ['width' => $w, 'height' => $h]);

        // 1) Try TSV label-based extraction first (eng+msa)
        $words = $this->getTsvWords($imagePath, ['en','ms']);
        Log::info('Words extracted for driving license', ['word_count' => count($words)]);
        if (!empty($words)) {
            // Name: right of NAME/NAMA label; if label missing, use a fixed top-right ROI
            $nameLabel = $this->findFirstLabelBox($words, ['NAMA','NAME']);
            if ($nameLabel) {
                list($rx,$ry,$rw,$rh) = $this->boxToCropRightBelow($nameLabel, $w, $h, 0.55, 0.10, 0.01);
                $ntext = $this->ocrCrop($imagePath, $rx, $ry, $rw, $rh, ['en','ms'], null, 7, 6, 1.2);
                $ntext = trim(strtok($ntext, "\n"));
                $ntext = $this->cleanNameCandidate($ntext);
                // Additional validation: ensure it's not a document title
                if ($ntext !== '' && !preg_match('/\b(LESEN|MEMANDU|DRIVING|LICEN[CS]E|KAD|PENGENALAN|MYKAD|PASSPORT)\b/i', $ntext)) {
                    $info['full_name'] = $ntext;
                }
            } else {
                // Fallback: use a fixed ROI positioned to capture the actual name area
                // Based on the image, the name is in the upper-right area below "MALAYSIA"
                $nx = (int)($w * 0.35); // Start from right side of photo
                $ny = (int)($h * 0.25); // Below "MALAYSIA" text
                $nw = (int)($w * 0.60); // Wide enough to capture full name
                $nh = (int)($h * 0.12); // Height for name text
                $ntext = $this->ocrCrop($imagePath, $nx, $ny, $nw, $nh, ['en','ms'], null, 7, 6, 1.2);
                $ntext = trim(strtok($ntext, "\n"));
                $ntext = $this->cleanNameCandidate($ntext);
                if ($ntext !== '' && !preg_match('/\b(LESEN|MEMANDU|DRIVING|LICEN[CS]E|KAD|PENGENALAN|MYKAD|PASSPORT)\b/i', $ntext)) {
                    $info['full_name'] = $ntext;
                }
            }

            // IC Number: right of NO. PENGENALAN / IDENTITY NO label
            $icLabel = $this->findFirstLabelBox($words, ['NO.','PENGENALAN']);
            if (!$icLabel) { $icLabel = $this->findFirstLabelBox($words, ['IDENTITY','NO']); }
            if ($icLabel) {
                list($rx,$ry,$rw,$rh) = $this->boxToCropRight($icLabel, $w, $h, 0.40, 0.10);
                $icText = $this->ocrCrop($imagePath, $rx, $ry, $rw, $rh, ['en','ms'], '0123456789-', 7, 6, 1.2);
                $icText = strtoupper(preg_replace('/\s+/', '', $icText));
                if ($normalized = $this->normalizeIcFromText($icText)) {
                    $info['ic_number'] = $normalized;
                    $yy = substr($normalized, 0, 2); $year = ((int)$yy > 30 ? '19' : '20') . $yy; $month = substr($normalized, 2, 2); $day = substr($normalized, 4, 2);
                    $info['dob'] = $day . '/' . $month . '/' . $year;
                }
            }

            // Address: precise bounding box extraction
            $addrLabel = $this->findFirstLabelBox($words, ['ALAMAT','ADDRESS']);
            if ($addrLabel) {
                // Find the first word that's not a label, positioned after the address label
                $addressStartWord = null;
                $labelRight = $addrLabel['right'];
                $labelBottom = $addrLabel['bottom'];
                
                // Look for words that are to the right and below the label
                foreach ($words as $word) {
                    $wordLeft = $word['left'];
                    $wordTop = $word['top'];
                    $wordText = trim($word['text']);
                    
                    // Skip empty words or words that are clearly labels
                    if (empty($wordText) || preg_match('/^(ALAMAT|ADDRESS)[:\s\/]*$/i', $wordText)) {
                        continue;
                    }
                    
                    // Check if word is positioned to the right of the label and below it
                    if ($wordLeft > $labelRight - 20 && $wordTop > $labelBottom - 10) {
                        $addressStartWord = $word;
                        break;
                    }
                }
                
                if ($addressStartWord) {
                    // Use the precise position of the first address word
                    $startX = max(0, $addressStartWord['left'] - 5); // Small margin
                    $startY = max(0, $addressStartWord['top'] - 5); // Small margin
                    $endX = min($w, $startX + (int)($w * 0.65)); // 65% width from start
                    $endY = min($h, $startY + (int)($h * 0.25)); // 25% height for address
                    
                    Log::info('Precise address crop coordinates:', [
                        'startX' => $startX, 'startY' => $startY, 
                        'endX' => $endX, 'endY' => $endY,
                        'width' => $endX - $startX, 'height' => $endY - $startY
                    ]);
                    
                    $addrText = $this->ocrCrop($imagePath, $startX, $startY, $endX - $startX, $endY - $startY, ['en','ms'], null, 6);
                    $addrText = trim($addrText);
                    if ($addrText !== '') {
                        $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $addrText)));
                        $info['address'] = implode("\n", $lines);
                    }
                } else {
                    // Fallback: use label position with calculated offset
                    $labelHeight = $addrLabel['bottom'] - $addrLabel['top'];
                    $startX = max(0, $addrLabel['left']);
                    $startY = $addrLabel['bottom'] + (int)($labelHeight * 0.8); // 80% of label height below
                    $endX = min($w, $startX + (int)($w * 0.65));
                    $endY = min($h, $startY + (int)($h * 0.25));
                    
                    Log::info('Fallback address crop coordinates:', [
                        'startX' => $startX, 'startY' => $startY, 
                        'endX' => $endX, 'endY' => $endY
                    ]);
                    
                    $addrText = $this->ocrCrop($imagePath, $startX, $startY, $endX - $startX, $endY - $startY, ['en','ms'], null, 6);
                    $addrText = trim($addrText);
                    if ($addrText !== '') {
                        $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $addrText)));
                        $info['address'] = implode("\n", $lines);
                    }
                }
            } else {
                // Fallback: use a fixed ROI positioned to capture only the address content
                $ax = (int)($w * 0.32); 
                $ay = (int)($h * 0.85); // Positioned at 85% height
                $aw = (int)($w * 0.62); 
                $ah = (int)($h * 0.15); // 15% height for address
                
                Log::info('Fixed fallback address crop coordinates:', [
                    'x' => $ax, 'y' => $ay, 'w' => $aw, 'h' => $ah
                ]);
                
                $addrText = $this->ocrCrop($imagePath, $ax, $ay, $aw, $ah, ['en','ms'], null, 6);
                $addrText = trim($addrText);
                if ($addrText !== '') {
                    $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $addrText)));
                    $info['address'] = implode("\n", $lines);
                }
            }
        }

        // 2) Fixed ROIs as fallback for common Malaysian license layout
        if ($info['full_name'] === 'Not found') {
            // Large name text near upper-right (avoid photo on left)
            $nx = (int)($w * 0.32); $ny = (int)($h * 0.20); $nw = (int)($w * 0.62); $nh = (int)($h * 0.12);
            $ntext = $this->ocrCrop($imagePath, $nx, $ny, $nw, $nh, ['en','ms'], null, 7, 6, 1.2);
            $ntext = trim(strtok($ntext, "\n"));
            $ntext = $this->cleanNameCandidate($ntext);
            if ($ntext !== '') $info['full_name'] = $ntext;
        }
        if ($info['ic_number'] === 'Not found') {
            $ix = (int)($w * 0.60); $iy = (int)($h * 0.32); $iw = (int)($w * 0.35); $ih = (int)($h * 0.10);
            $itext = $this->ocrCrop($imagePath, $ix, $iy, $iw, $ih, ['en','ms'], '0123456789-', 7, 6, 1.2);
            $itext = strtoupper(preg_replace('/\s+/', '', $itext));
            if ($normalized = $this->normalizeIcFromText($itext)) {
                $info['ic_number'] = $normalized;
                $yy = substr($normalized, 0, 2); $year = ((int)$yy > 30 ? '19' : '20') . $yy; $month = substr($normalized, 2, 2); $day = substr($normalized, 4, 2);
                $info['dob'] = $day . '/' . $month . '/' . $year;
            }
        }
        if ($info['address'] === 'Not found') {
            // Final fallback: use precise positioning for address
            Log::warning('Address not found in previous attempts. Using final fallback for address.');
            $ax = (int)($w * 0.32); 
            $ay = (int)($h * 0.85); // Positioned at 85% height
            $aw = (int)($w * 0.62); 
            $ah = (int)($h * 0.15); // 15% height for address
            
            Log::info('Final fallback address crop coordinates:', [
                'x' => $ax, 'y' => $ay, 'w' => $aw, 'h' => $ah
            ]);
            
            $atext = $this->ocrCrop($imagePath, $ax, $ay, $aw, $ah, ['en','ms'], null, 6);
            $atext = trim($atext);
            if ($atext !== '') {
                $lines = array_filter(array_map('trim', preg_split('/\r?\n/', $atext)));
                $info['address'] = implode("\n", $lines);
            }
        }

        Log::info('Driving license extraction completed', ['info' => $info]);
        return $info;
    }

	private function buildWordsByLine(array $words): array
	{
		$map = [];
		foreach ($words as $w) {
			$k = $w['lineKey'];
			if (!isset($map[$k])) $map[$k] = [];
			$map[$k][] = $w;
		}
		foreach ($map as $k => $arr) {
			usort($arr, function ($a, $b) { return $a['left'] <=> $b['left']; });
			$map[$k] = $arr;
		}
		return $map;
	}

	private function extractRightTextSameLine(array $wordsByLine, array $labelTokenSets): ?string
	{
		foreach ($wordsByLine as $lineKey => $arr) {
			$upperLine = implode(' ', array_map(function ($w) { return mb_strtoupper($w['text']); }, $arr));
			$matchesSet = false;
			$labelRight = null;
			foreach ($labelTokenSets as $tokens) {
				$pattern = '/\b' . implode('.*?', array_map(function ($t){ return preg_quote(mb_strtoupper($t), '/'); }, $tokens)) . '\b/';
				if (preg_match($pattern, $upperLine)) {
					$matchesSet = true;
					// Compute rightmost x among label tokens that appear in this line
					$tokSet = array_flip(array_map('mb_strtoupper', $tokens));
					$right = 0;
					foreach ($arr as $w) {
						$uw = mb_strtoupper($w['text']);
						if (isset($tokSet[$uw])) {
							$r = $w['left'] + $w['width'];
							if ($r > $right) $right = $r;
						}
					}
					$labelRight = $right ?: ($arr[0]['left'] + 10);
					break;
				}
			}
			if ($matchesSet && $labelRight !== null) {
				$collected = [];
				foreach ($arr as $w) {
					if ($w['left'] > $labelRight + 4) $collected[] = $w['text'];
				}
				$txt = trim(implode(' ', $collected));
				if ($txt !== '') return $txt;
			}
		}
		return null;
	}

	private function boxToCropRightBelow(array $box, int $imgW, int $imgH, float $widthFrac, float $heightFrac, float $yMarginFrac = 0.04): array
	{
		$x = min($imgW - 10, (int)($box['right'] + 6));
		$hPix = max(12, (int)($imgH * $heightFrac));
		$y = min($imgH - $hPix - 1, (int)($box['bottom'] + (int)($imgH * $yMarginFrac)));
		$w = max(20, (int)($imgW * $widthFrac));
		return [$x,$y,$w,$hPix];
	}

    private function cleanNameCandidate(string $name): string
    {
        $n = trim($name);
        $n = preg_replace('/^(NAME|NAMA)[:\s]*/i', '', $n);
        $n = preg_replace('/[^A-Z\s\-\']+/i', ' ', $n);
        $n = trim(preg_replace('/\s+/', ' ', $n));
        
        // Remove common document titles and labels
        $n = preg_replace('/\b(LESEN\s+MEMANDU|DRIVING\s+LICEN[CS]E|KAD\s+PENGENALAN|MYKAD|PASSPORT|PASSPORT\s+NO)\b/i', '', $n);
        $n = preg_replace('/\b(MALAYSIA|WARGANEGARA|LELAKI|PEREMPUAN|MALE|FEMALE)\b/i', '', $n);
        $n = trim(preg_replace('/\s+/', ' ', $n));
        
        $parts = preg_split('/\s+/', $n);
        while (!empty($parts) && mb_strlen(end($parts)) === 1) { array_pop($parts); }
        return trim(implode(' ', $parts));
    }

    private function readImageWithEasyOcr(string $imagePath, array $langs = ['en','ms']): array
    {
        $langArg = implode(',', $langs);
        $cacheKey = md5($imagePath . '|' . $langArg);
        if (isset($this->ocrCache[$cacheKey])) {
            return $this->ocrCache[$cacheKey];
        }

        $script = base_path('scripts/easyocr_runner.py');
        if (!is_file($script)) {
            throw new \RuntimeException('EasyOCR script not found at '.$script);
        }

        $python = '/opt/homebrew/bin/python3';
        if (!is_file($python)) {
            $python = trim(shell_exec('which python3') ?? 'python3');
        }

        $process = new Process([$python, $script, $imagePath, $langArg]);
        $process->setTimeout(120);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new \RuntimeException('EasyOCR failed: '.$process->getErrorOutput());
        }
        $output = $process->getOutput();
        $data = json_decode($output, true);
        if (!is_array($data)) {
            throw new \RuntimeException('EasyOCR returned invalid JSON: '.$output);
        }
        $data['items'] = $data['items'] ?? [];
        foreach ($data['items'] as &$item) {
            $item['lineKey'] = 'easy-' . ($item['top'] ?? 0) . '-' . ($item['left'] ?? 0);
        }

        return $this->ocrCache[$cacheKey] = $data;
    }

    private function easyOcrLines(string $imagePath, array $langs = ['en','ms']): array
    {
        $data = $this->readImageWithEasyOcr($imagePath, $langs);
        $items = $data['items'] ?? [];
        $lines = [];
        foreach ($items as $item) {
            $key = (string)round($item['top'] ?? 0, 0);
            if (!isset($lines[$key])) {
                $lines[$key] = [
                    'texts' => [],
                    'bbox' => [
                        'left' => $item['left'],
                        'top' => $item['top'],
                        'right' => $item['right'],
                        'bottom' => $item['bottom'],
                    ],
                ];
            }
            $lines[$key]['texts'][] = $item['text'];
            $lines[$key]['bbox']['left'] = min($lines[$key]['bbox']['left'], $item['left']);
            $lines[$key]['bbox']['top'] = min($lines[$key]['bbox']['top'], $item['top']);
            $lines[$key]['bbox']['right'] = max($lines[$key]['bbox']['right'], $item['right']);
            $lines[$key]['bbox']['bottom'] = max($lines[$key]['bbox']['bottom'], $item['bottom']);
        }
        ksort($lines, SORT_NUMERIC);
        foreach ($lines as $key => $line) {
            $lines[$key]['text'] = trim(implode(' ', $line['texts']));
        }
        return array_values($lines);
    }

    private function collectAddressFromLines(array $lines, array $upperLines, callable $isAddressCue, string $stopTokens): string
    {
        $address = [];
        $started = false;
        foreach ($upperLines as $i => $u) {
            if (!$started && (preg_match('/(ALAMAT|ADDRESS)/', $u) || $isAddressCue($u))) {
                $started = true;
                $first = trim(preg_replace('/^(ALAMAT|ADDRESS)[:\s]*/', '', $lines[$i]));
                $address[] = $first !== '' ? $first : $lines[$i];
                for ($j = $i + 1; $j < min($i + 6, count($lines)); $j++) {
                    $u2 = mb_strtoupper($lines[$j]);
                    if (preg_match($stopTokens, $u2)) break;
                    if (!$isAddressCue($u2) && !preg_match('/\d/', $lines[$j]) && count($address) > 1) break;
                    $address[] = $lines[$j];
                }
                break;
            }
        }
        $address = array_filter(array_map('trim', $address));
        return $address ? implode("\n", $address) : '';
    }

    private function cropDocument(string $imagePath): ?string
    {
        $python = '/opt/homebrew/bin/python3';
        if (!is_file($python)) {
            $python = trim(shell_exec('which python3') ?? 'python3');
        }

        $script = base_path('scripts/document_cropper.py');
        if (!is_file($script)) {
            return null;
        }

        $outputPath = storage_path('app/public/cropped_' . uniqid() . '.png');
        $process = new Process([$python, $script, $imagePath, $outputPath]);
        $process->setTimeout(60);
        $process->run();

        if (!$process->isSuccessful()) {
            Log::warning('Document cropper failed', ['error' => $process->getErrorOutput()]);
            @unlink($outputPath);
            return null;
        }

        $json = json_decode($process->getOutput(), true);
        if (!is_array($json) || empty($json['success']) || empty($json['output_path'])) {
            Log::warning('Document cropper returned invalid response', ['output' => $process->getOutput()]);
            @unlink($outputPath);
            return null;
        }

        return $json['output_path'];
    }
}
