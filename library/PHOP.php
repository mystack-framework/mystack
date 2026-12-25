<?php

/**
 * ============================================================================
 * Class: PHOP
 * Title: Media & File Processor
 * ============================================================================
 * 
 * Versatile helpers for image manipulation, video handling, ZIP archive creation/extraction, and advanced text processing workflows.
 * 
 * Features:
 * - Image resizing, cropping, and optimization.
 * - ZIP archive creation and extraction.
 * - Text processing and formatting helpers.
 * 
 * Usage Example:
 * ```php
 * PHOP::resize('uploads/avatar.png', 200, 200);
 * PHOP::zip('archive.zip', ['file1.txt', 'file2.jpg']);
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */



class PHOP {

    /**
     * Parse Options and Aliases
     */
    private static function parseOptions($options) {
        $defaults = [
            'width'    => null,  'height' => null,
            'quality'  => 90,    'format' => 'auto',
            'crop'     => false, 'gray'   => false,
            'flip'     => null,  'size'   => null, // e.g., '1MB', '500KB-1MB'
            // Video Specific Options
            'seek'     => 0,     // Start time (e.g., '00:00:05' or 5)
            'duration' => null,  // Duration for GIF (e.g., 3)
            'fps'      => 12     // Frames per second for GIF
        ];

        $aliases = [
            'w' => 'width',   'h' => 'height', 
            'q' => 'quality', 'f' => 'format', 'ext' => 'format',
            'c' => 'crop',    'g' => 'gray',   'bw' => 'gray',
            's' => 'size',    'target' => 'size',
            'start' => 'seek', 'ss' => 'seek', 'time' => 'duration', 't' => 'duration', 'r' => 'fps'
        ];

        $parsed = $defaults;
        foreach ($options as $key => $val) {
            $key = strtolower(trim($key));
            $standard = isset($aliases[$key]) ? $aliases[$key] : $key;
            if (array_key_exists($standard, $parsed)) $parsed[$standard] = $val;
        }
        return $parsed;
    }

    /**
     * Human readable size (KB/MB) to Bytes Converter
     */
    private static function parseBytes($sizeStr) {
        if (!$sizeStr) return 0;
        if (!is_scalar($sizeStr) || !preg_match('/^\s*(\d+(?:\.\d+)?)\s*(KB|MB|GB)?\s*$/i', (string) $sizeStr, $matches)) {
            return 0;
        }
        $val = (float)$matches[1];
        $unit = strtoupper(isset($matches[2]) ? $matches[2] : 'B');
        switch($unit) {
            case 'KB': return $val * 1024;
            case 'MB': return $val * 1048576;
            case 'GB': return $val * 1073741824;
            default: return $val;
        }
    }

    private static function resolvePublicIps(string $url): ?array {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) return null;
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) return null;
        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return null;
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) return null;

        $isPublic = static fn (string $ip): bool => filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) !== false;

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return $isPublic($host) ? ['host' => $host, 'port' => $port, 'ips' => [$host]] : null;
        }
        $ips = [];
        if (function_exists('dns_get_record')) {
            $recs = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($recs)) {
                foreach ($recs as $r) {
                    $ip = $r['ip'] ?? ($r['ipv6'] ?? '');
                    if ($ip !== '') $ips[] = $ip;
                }
            }
        }
        if ($ips === []) {
            $resolved = gethostbynamel($host);
            if (is_array($resolved)) $ips = $resolved;
        }
        if ($ips === []) return null;
        foreach ($ips as $ip) {
            if (!$isPublic($ip)) return null;
        }
        return ['host' => $host, 'port' => $port, 'ips' => array_values(array_unique($ips))];
    }

    /**
     * Bulletproof Source Fetcher
     */
    private static function fetchSource($source) {
        if (preg_match('/^data:image\/(\w+);base64,/', $source, $m)) return base64_decode(substr($source, strpos($source, ',') + 1));
        if (filter_var($source, FILTER_VALIDATE_URL)) {
            $currentUrl = (string) $source;
            $scheme = strtolower((string) parse_url($currentUrl, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                throw new \InvalidArgumentException('PHOP only supports HTTP(S) remote sources.');
            }
            if (!function_exists('curl_init')) {
                throw new \RuntimeException('PHOP requires cURL to fetch remote HTTP(S) sources safely.');
            }
            for ($hop = 0; $hop <= 3; $hop++) {
                $target = self::resolvePublicIps($currentUrl);
                if ($target === null) {
                    throw new \InvalidArgumentException('PHOP blocked unsafe or private remote URL.');
                }
                $ch = curl_init($currentUrl);
                if ($ch === false) return false;
                $opts = [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_TIMEOUT => 20,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_SSL_VERIFYHOST => 2,
                    CURLOPT_RESOLVE => [$target['host'] . ':' . $target['port'] . ':' . $target['ips'][0]],
                ];
                if (defined('CURLPROTO_HTTPS')) {
                    $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
                }
                curl_setopt_array($ch, $opts);
                $data = curl_exec($ch);
                $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $redirectUrl = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                curl_close($ch);

                if (in_array($status, [301, 302, 303, 307, 308], true) && $redirectUrl !== '') {
                    if ($hop === 3) return false;
                    $currentUrl = $redirectUrl;
                    continue;
                }
                return ($data !== false && $status >= 200 && $status < 300) ? $data : false;
            }
            return false;
        }
        if (is_file($source)) return @file_get_contents($source);
        return $source; 
    }

    /**
     * 🌟 THE MAIN IMAGE OPTIMIZER ENGINE (With Target Size AI) 🌟
     */
    public static function img($source, $output = 'preview', $options = []) {
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('PHOP Image: GD extension is not enabled.');
        }
        ini_set('memory_limit', '512M'); 
        
        $opts = self::parseOptions($options);
        $data = self::fetchSource($source);
        if (!$data) throw new \Exception("PHOP: Source unreachable or empty.");

        $orig_img = @imagecreatefromstring($data);
        if (!$orig_img) throw new \Exception("PHOP: Invalid image format.");

        $orig_w = max(1, imagesx($orig_img));
        $orig_h = max(1, imagesy($orig_img));

        $target_w = $opts['width'] ? max(1, (int) $opts['width']) : $orig_w;
        $target_h = $opts['height'] ? max(1, (int) $opts['height']) : $orig_h;

        if ($opts['width'] && !$opts['height']) $target_h = max(1, (int)($orig_h * ($target_w / $orig_w)));
        elseif (!$opts['width'] && $opts['height']) $target_w = max(1, (int)($orig_w * ($target_h / $orig_h)));

        $format = strtolower((string) $opts['format']);
        if ($format === 'auto' && strpos($output, '.') !== false) $format = strtolower(pathinfo($output, PATHINFO_EXTENSION));
        if ($format === 'auto' || $format === '') $format = 'jpg';

        $max_bytes = 0;
        if ($opts['size']) {
            if (strpos($opts['size'], '-') !== false) {
                $parts = explode('-', $opts['size'], 2);
                $max_bytes = self::parseBytes($parts[1] ?? $parts[0]);
            } else {
                $max_bytes = self::parseBytes($opts['size']);
            }
        }

        $current_q = max(1, min(100, (int) $opts['quality']));
        $scale_factor = 1.0;
        $final_data = '';
        $attempts = 0;
        $mime = 'image/jpeg';

        do {
            $attempts++;
            $calc_w = max(1, (int)($target_w * $scale_factor));
            $calc_h = max(1, (int)($target_h * $scale_factor));

            $canvas = imagecreatetruecolor($calc_w, $calc_h);
            if ($canvas === false) {
                throw new \RuntimeException('PHOP: Unable to allocate image canvas.');
            }
            imagealphablending($canvas, false); imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
            imagefilledrectangle($canvas, 0, 0, $calc_w, $calc_h, $transparent);

            if ($opts['crop']) {
                $src_r = $orig_w / $orig_h; $dst_r = $calc_w / $calc_h;
                if ($src_r > $dst_r) { $crop_w = (int)($orig_h * $dst_r); $crop_h = $orig_h; $src_x = (int)(($orig_w - $crop_w) / 2); $src_y = 0; } 
                else { $crop_w = $orig_w; $crop_h = (int)($orig_w / $dst_r); $src_x = 0; $src_y = (int)(($orig_h - $crop_h) / 2); }
                imagecopyresampled($canvas, $orig_img, 0, 0, $src_x, $src_y, $calc_w, $calc_h, $crop_w, $crop_h);
            } else {
                imagecopyresampled($canvas, $orig_img, 0, 0, 0, 0, $calc_w, $calc_h, $orig_w, $orig_h);
            }

            if ($opts['gray']) imagefilter($canvas, IMG_FILTER_GRAYSCALE);
            if ($opts['flip']) imageflip($canvas, ($opts['flip'] == 'v') ? IMG_FLIP_VERTICAL : (($opts['flip'] == 'b') ? IMG_FLIP_BOTH : IMG_FLIP_HORIZONTAL));

            ob_start();
            switch ($format) {
                case 'png': $mime = 'image/png'; imagepng($canvas, null, max(0, min(9, (int) round(9 - ($current_q / 100 * 9))))); break;
                case 'webp': $mime = 'image/webp'; imagewebp($canvas, null, $current_q); break;
                case 'gif': $mime = 'image/gif'; imagegif($canvas); break;
                default: imagejpeg($canvas, null, $current_q);
            }
            $final_data = ob_get_clean();
            $current_size = strlen($final_data);
            imagedestroy($canvas);

            if ($max_bytes > 0 && $current_size > $max_bytes) {
                $current_q -= 10;
                if ($current_q < 20) { $current_q = 60; $scale_factor *= 0.85; }
                if ($attempts >= 15) break; 
                continue; 
            }
            break; 
        } while (true);

        imagedestroy($orig_img);

        if ($output === 'raw' || $output === 'return') return $final_data;
        if ($output === 'preview' || $output === 'show') { header("Content-Type: " . $mime); echo $final_data; exit; }
        
        if (@file_put_contents($output, $final_data, LOCK_EX) === false) {
            throw new \RuntimeException("PHOP: Unable to write output file.");
        }
        return $output; 
    }

    /**
     * 🎬 FULL POTENTIAL VIDEO ENGINE (Video to High-Quality GIF / Single Image)
     * Requires: FFmpeg installed on the server.
     */
    public static function video($source, $output = 'preview', $options = []) {
        if (!function_exists('exec')) throw new \Exception("PHOP Video: exec() function is disabled.");
        if (filter_var($source, FILTER_VALIDATE_URL) && self::resolvePublicIps((string) $source) === null) {
            throw new \InvalidArgumentException('PHOP blocked unsafe or private remote video URL.');
        }

        $opts = self::parseOptions($options);
        $format = strtolower((string) $opts['format']);
        
        if ($format === 'auto' && strpos($output, '.') !== false) {
            $format = strtolower(pathinfo($output, PATHINFO_EXTENSION));
        }
        $format = preg_replace('/[^a-z0-9]/', '', $format) ?: 'gif';
        if ($format === 'auto' || !in_array($format, ['gif', 'webp', 'jpg', 'jpeg', 'png'], true)) {
            $format = 'gif';
        }

        // Scale Handling
        $w = ($opts['width'] && (int) $opts['width'] > 0) ? (string) (int) $opts['width'] : '-1';
        $h = ($opts['height'] && (int) $opts['height'] > 0) ? (string) (int) $opts['height'] : '-1';
        if ($w === '-1' && $h === '-1' && in_array($format, ['gif', 'webp'], true)) $w = '480'; // Default width for GIF to save memory
        $scale_filter = "scale={$w}:{$h}:flags=lanczos";

        // Build Base Command
        $cmd = "ffmpeg -y -hide_banner -loglevel error ";
        if (filter_var($source, FILTER_VALIDATE_URL)) {
            $cmd .= "-protocol_whitelist " . escapeshellarg('http,https,tcp,tls') . " ";
        }

        // Fast Seeking (Applying before Input)
        if ($opts['seek']) $cmd .= "-ss " . escapeshellarg((string) $opts['seek']) . " ";

        $cmd .= "-i " . escapeshellarg((string) $source) . " ";

        // Output & Temp File Logic
        $is_temp = false;
        $out_path = $output;
        if (in_array($output, ['preview', 'show', 'raw', 'return'], true)) {
            $is_temp = true;
            $tempBase = tempnam(sys_get_temp_dir(), 'phop_vid_');
            if ($tempBase === false) throw new \RuntimeException('Unable to create a temporary video output file.');
            $out_path = $tempBase . '.' . $format;
            @unlink($tempBase);
        }

        // Logic Based on Output Type
        if (in_array($format, ['gif', 'webp'], true)) {
            // HIGH-QUALITY GIF MAKER (Using palettegen & paletteuse for crystal clear colors)
            $duration = $opts['duration'] ? max(0.1, min(300.0, (float) $opts['duration'])) : 3;
            $fps = $opts['fps'] ? max(1, min(60, (int) $opts['fps'])) : 12;

            $cmd .= "-t " . escapeshellarg((string) $duration) . " ";
            // The magic filter for High-Quality GIF
            $complex_filter = "fps={$fps},{$scale_filter},split[s0][s1];[s0]palettegen[p];[s1][p]paletteuse";
            $cmd .= "-filter_complex " . escapeshellarg($complex_filter) . " ";
            
            if ($format === 'webp') {
                $webpQ = max(1, min(100, (int) ($opts['quality'] ?? 80)));
                $cmd .= "-vcodec libwebp -lossless 0 -qscale " . escapeshellarg((string) $webpQ) . " -loop 0 ";
            }
        } else {
            // EXTRACT SINGLE FRAME (Image like JPG/PNG)
            $cmd .= "-vframes 1 -q:v 2 ";
            if ($w !== '-1' || $h !== '-1') $cmd .= "-vf " . escapeshellarg($scale_filter) . " ";
        }

        $cmd .= escapeshellarg($out_path) . " 2>&1";
        
        // Execute FFmpeg
        exec($cmd, $cmd_output, $return_var);

        if ($return_var !== 0 || !file_exists($out_path)) {
            throw new \Exception("PHOP FFmpeg Error: " . implode("\n", $cmd_output));
        }

        // Handle File Output
        if ($is_temp) {
            $data = file_get_contents($out_path);
            @unlink($out_path); // Remove temp file
            
            if ($output === 'raw' || $output === 'return') return $data;
            
            $mime = 'image/' . ($format === 'jpg' ? 'jpeg' : $format);
            header("Content-Type: " . $mime);
            echo $data;
            exit;
        }

        return $out_path;
    }

    /**
     * 🗜️ ZIP Compressor
     */
    public static function zip($source, $output_path) {
        if (!extension_loaded('zip')) throw new \Exception("PHOP: ZIP extension not enabled.");
        $zip = new ZipArchive();
        if ($zip->open($output_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === TRUE) {
            if (is_dir($source)) {
                $base = realpath($source);
                if ($base === false) {
                    $zip->close();
                    return false;
                }
                $baseLen = strlen($base) + 1;
                $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source), RecursiveIteratorIterator::LEAVES_ONLY);
                foreach ($files as $name => $file) {
                    if (!$file->isDir()) {
                        $entry = str_replace('\\', '/', substr((string) $file->getRealPath(), $baseLen));
                        if (!$zip->addFile((string) $file->getRealPath(), $entry)) {
                            $zip->close();
                            return false;
                        }
                    }
                }
            } elseif (is_file($source)) {
                if (!$zip->addFile($source, basename($source))) {
                    $zip->close();
                    return false;
                }
            } else {
                $zip->close();
                return false;
            }
            return $zip->close() ? $output_path : false;
        }
        return false;
    }

    /**
     * 📝 Text & Data Optimizer
     */
    public static function text($data, $action = 'compress') {
        if ($action === 'compress') return base64_encode(gzdeflate($data, 9));
        if ($action === 'decompress') return gzinflate(base64_decode($data));
        if ($action === 'json_minify') return json_encode(json_decode($data, true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        
        if ($action === 'html') return preg_replace(['/\>[^\S ]+/s', '/[^\S ]+\</s', '/(\s)+/s', '/<!--(.|\s)*?-->/'], ['>', '<', '\\1', ''], $data);
        if ($action === 'css') return preg_replace(['!/\*[^*]*\*+([^/][^*]*\*+)*/!', '/\s*([{}|:;,])\s+/'], ['', '$1'], str_replace(["\r\n", "\r", "\n", "\t"], '', $data));
        
        return $data;
    }
}
?>
