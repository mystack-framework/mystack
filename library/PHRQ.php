<?php

/**
 * ============================================================================
 * Class: PHRQ
 * Title: HTTP Request Manager
 * ============================================================================
 * 
 * Manages server-to-server and browser HTTP requests. Handles CORS/CSP policies, response statuses, large file streaming, and powers the Live Map.
 * 
 * Features:
 * - Server-to-server HTTP client (GET, POST, multipart).
 * - CORS and Content Security Policy (CSP) management.
 * - Large file streaming and secure output.
 * - Live Map integration for request tracing.
 * 
 * Usage Example:
 * ```php
 * $response = PHRQ::get('https://api.example.com/data');
 * PHRQ::cross(true); // Self-aware cross-origin policy
 * PHRQ::download('path/to/file.pdf');
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */



class PHRQ
{
    private static ?array $liveMapHostInfo = null;

    /**
     * Send an HTTP request from PHP using cURL.
     *
     * @param string $method HTTP method (GET/POST/PUT/PATCH/DELETE/HEAD/OPTIONS/CUSTOM).
     * @param string $url URL to send the request to.
     * @param array $headers Associative array of request headers.
     * @param mixed $body Request body data.
     * @param array $options cURL options.
     * @return mixed Response data.
     */
    public static function php($method, $url, $headers = [], $body = null, $options = [])
    {
        $ch = null;
        try {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (!in_array($scheme, ['http', 'https'], true)) {
                throw new InvalidArgumentException('Only HTTP and HTTPS URLs are supported.');
            }

            $ch = curl_init($url);

            if ($ch === false) {
                throw new Exception('Failed to initialize cURL');
            }

            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, strtoupper($method));

            $normalizedHeaders = [];
            foreach ((array) $headers as $key => $value) {
                $line = is_int($key) ? (string) $value : ((string) $key . ': ' . (string) $value);
                if (preg_match('/[\r\n]/', $line))
                    throw new \InvalidArgumentException('HTTP headers cannot contain line breaks.');
                $normalizedHeaders[] = $line;
            }

            if ($body !== null) {
                if (is_array($body)) {
                    $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $hasContentType = false;
                    foreach ($normalizedHeaders as $headerLine) {
                        if (stripos($headerLine, 'Content-Type:') === 0) {
                            $hasContentType = true;
                            break;
                        }
                    }
                    if (!$hasContentType)
                        $normalizedHeaders[] = 'Content-Type: application/json';
                }
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }

            if ($normalizedHeaders !== [])
                curl_setopt($ch, CURLOPT_HTTPHEADER, $normalizedHeaders);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
            curl_setopt($ch, CURLOPT_TIMEOUT, 20);

            foreach ($options as $key => $value) {
                if ($key === 'ssl') {
                    continue;
                }
                if (is_string($key) && defined($key)) {
                    curl_setopt($ch, constant($key), $value);
                }
            }

            // TLS verification is a framework invariant and cannot be disabled by
            // request options. This is deliberately applied after custom options.
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

            $response = curl_exec($ch);
            if ($response === false) {
                throw new Exception(curl_error($ch));
            }

            $decoded_response = json_decode($response, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decoded_response;
            }
            return $response;
        } catch (\Throwable $e) {
            return $e->getMessage();
        } finally {
            if ($ch instanceof \CurlHandle || is_resource($ch))
                curl_close($ch);
        }
    }

    /**
     * Generate JavaScript code for sending an HTTP request using XHR.
     *
     * @param string $method HTTP method (GET/POST/PUT/PATCH/DELETE/HEAD/OPTIONS/CUSTOM).
     * @param string $url URL to send the request to.
     * @param array $headers Associative array of request headers.
     * @param mixed $body Request body data.
     * @param array $options XHR options.
     * @return string JavaScript code.
     */
    public static function js($method, $url, $headers = [], $body = null, $options = [])
    {
        $jsFunction = <<<JS
async function(method, url, headers, body, options) {
    try {
        var xhr = new XMLHttpRequest();
        options = options || {};
        xhr.open(method, url, true);
        if (Number.isFinite(options.timeout) && options.timeout > 0) xhr.timeout = options.timeout;
        if (options.withCredentials === true) xhr.withCredentials = true;

        if (headers) {
            for (var key in headers) {
                xhr.setRequestHeader(key, headers[key]);
            }
        }

        if (body !== null && typeof body === 'object' && !(body instanceof FormData) && !(body instanceof Blob)) {
            var hasContentType = Object.keys(headers || {}).some(key => key.toLowerCase() === 'content-type');
            if (!hasContentType) xhr.setRequestHeader('Content-Type', 'application/json');
            body = JSON.stringify(body);
        }
        xhr.send(body);

        return new Promise((resolve, reject) => {
            xhr.onreadystatechange = function() {
                if (xhr.readyState === XMLHttpRequest.DONE) {
                    var responseText = xhr.responseText;
                    var contentType = xhr.getResponseHeader('Content-Type');
                    if (contentType && contentType.indexOf('application/json') !== -1 && responseText !== '') {
                        try { responseText = JSON.parse(responseText); }
                        catch (parseError) { reject(parseError); return; }
                    }
                    if (xhr.status >= 200 && xhr.status < 300) resolve(responseText);
                    else {
                        var error = new Error('HTTP ' + xhr.status);
                        error.status = xhr.status;
                        error.response = responseText;
                        reject(error);
                    }
                }
            };
            xhr.onerror = function() {
                reject(new Error(xhr.statusText || 'Network request failed'));
            };
            xhr.ontimeout = function() { reject(new Error('Request timed out')); };
        });
    } catch (e) {
        console.error('XHR request failed:', e);
        throw e;
    }
}
JS;
        // Call the function and return its code with await keyword
        $encodeFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR;
        return 'async function() { return await (' . $jsFunction . ')('
            . json_encode((string) $method, $encodeFlags) . ', '
            . json_encode((string) $url, $encodeFlags) . ', '
            . json_encode($headers, $encodeFlags) . ', '
            . json_encode($body, $encodeFlags) . ', '
            . json_encode($options, $encodeFlags)
            . '); }';
    }


    /**
     * Set HTTP response headers for API responses.
     *
     * @param string $method HTTP method for the request (e.g., "GET", "POST").
     * @param string $origin CORS origin (default is "*").
     * @param string $contentType MIME type of the response content (default is 'application/json').
     * @param array $additionalHeaders Array of additional headers to set.
     */
    public static function header($method = 'GET', $origin = '*', $contentType = 'application/json', $additionalHeaders = [])
    {
        header('Content-Type: ' . $contentType);
        $headers = '*';
        $requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method === 'auto') {
            $method = $requestMethod;
        }
        if (strtoupper($method) === 'POST') {
            $method = 'POST, OPTIONS';
            $headers = 'Content-Type, Authorization';
        }
        header("Access-Control-Allow-Methods: $method");
        header("Access-Control-Allow-Origin: $origin");
        header("Access-Control-Allow-Headers: " . $headers);
        header('Access-Control-Max-Age: 86400');
        foreach ($additionalHeaders as $key => $value) {
            header("$key: $value");
        }
        if ($requestMethod === 'OPTIONS') {
            self::status(204);
            exit(0);
        }
    }


    /**
     * Enable or disable CORS for API responses.
     *
     * @param bool $enable True to enable CORS, false to disable.
     * @param string $origin CORS origin (default is '*').
     */
    public static function cross($enable = true, string|array $origin = '*', bool $credentials = false)
    {
        if ($enable) {
            $requestedOrigin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
            $selfOrigin = self::requestOrigin();
            $configured = is_array($origin) ? $origin : [$origin];
            $allowed = [];
            foreach ($configured as $candidate) {
                $normalized = self::normalizeOrigin((string) $candidate, $selfOrigin);
                if ($normalized === null) {
                    throw new \InvalidArgumentException('CORS origins must be *, self, a domain/IP, or an absolute HTTP(S) origin.');
                }
                $allowed[] = $normalized;
            }
            $allowed = array_values(array_unique($allowed));
            if ($credentials && in_array('*', $allowed, true)) {
                throw new \InvalidArgumentException('Credentialed CORS cannot use a wildcard origin.');
            }

            $responseOrigin = null;
            if (in_array('*', $allowed, true)) {
                $responseOrigin = '*';
            } elseif ($requestedOrigin !== '' && in_array(self::normalizeOrigin($requestedOrigin, $selfOrigin), $allowed, true)) {
                $responseOrigin = $requestedOrigin;
            } elseif ($requestedOrigin === '' && in_array($selfOrigin, $allowed, true)) {
                $responseOrigin = $selfOrigin;
            }

            if ($responseOrigin !== null) {
                header("Access-Control-Allow-Origin: {$responseOrigin}");
            }
            header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
            header("Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token, X-XSRF-Token");
            if (!in_array('*', $allowed, true)) {
                self::appendVary('Origin');
            }
            if ($credentials) {
                header('Access-Control-Allow-Credentials: true');
            }

            if (!self::hasResponseHeader('Content-Security-Policy')) {
                $connectSources = ["'self'", 'https:', 'wss:'];
                $scriptSources = ["'self'", "'unsafe-inline'", "'unsafe-eval'", "https://static.cloudflareinsights.com", "https://cdn.jsdelivr.net"];
                $styleSources = ["'self'", "'unsafe-inline'", "https:"];
                $imgSources = ["'self'", 'data:', 'blob:', 'https:'];
                $fontSources = ["'self'", 'data:', 'https:'];

                if (in_array('*', $allowed, true)) {
                    $connectSources[] = '*';
                    $styleSources[] = '*';
                    $imgSources[] = '*';
                    $fontSources[] = '*';
                } else {
                    foreach ($allowed as $allowedOrigin) {
                        if ($allowedOrigin !== '*' && $allowedOrigin !== $selfOrigin) {
                            $connectSources[] = $allowedOrigin;
                            $scriptSources[] = $allowedOrigin;
                        }
                    }
                }
                $connectSources[] = 'https://cloudflareinsights.com';
                
                $connectSrc = implode(' ', array_unique($connectSources));
                $scriptSrc = implode(' ', array_unique($scriptSources));
                $styleSrc = implode(' ', array_unique($styleSources));
                $imgSrc = implode(' ', array_unique($imgSources));
                $fontSrc = implode(' ', array_unique($fontSources));

                header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; script-src {$scriptSrc}; script-src-elem {$scriptSrc}; style-src {$styleSrc}; img-src {$imgSrc}; font-src {$fontSrc}; connect-src {$connectSrc}; worker-src 'self' blob:");
            }
            
            if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
                http_response_code($requestedOrigin !== '' && $responseOrigin === null ? 403 : 204);
                exit(0);
            }
        } else {
            if (!self::hasResponseHeader('Content-Security-Policy')) {
                header("Content-Security-Policy: default-src 'self'; base-uri 'self'; object-src 'none'; frame-ancestors 'self'; form-action 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://static.cloudflareinsights.com; script-src-elem 'self' 'unsafe-inline' https://static.cloudflareinsights.com; style-src 'self' 'unsafe-inline' https:; img-src 'self' data: blob: https:; font-src 'self' data: https:; connect-src 'self' https://cloudflareinsights.com wss:; worker-src 'self' blob:");
            }
        }
    }

    private static function requestOrigin(): string
    {
        $secure = class_exists('PHRO', false) && is_callable(['PHRO', 'secure'])
            ? PHRO::secure()
            : (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off');
        $scheme = $secure ? 'https' : 'http';
        $host = preg_replace('/[^a-zA-Z0-9.\-:\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        if ($host === '') {
            $host = 'localhost';
        }
        return $scheme . '://' . $host;
    }

    private static function normalizeOrigin(string $origin, string $selfOrigin): ?string
    {
        $origin = trim($origin);
        if ($origin === '*')
            return '*';
        if ($origin === '' || strtolower($origin) === 'self')
            return $selfOrigin;
        if (!str_contains($origin, '://')) {
            $origin = (str_starts_with($selfOrigin, 'https://') ? 'https://' : 'http://') . $origin;
        }
        $parts = parse_url($origin);
        if (!is_array($parts) || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true) || empty($parts['host']))
            return null;
        if (isset($parts['user']) || isset($parts['pass']) || !empty($parts['query']) || !empty($parts['fragment']))
            return null;
        if (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
            return null;
        $normalized = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
        if (isset($parts['port']))
            $normalized .= ':' . (int) $parts['port'];
        return $normalized;
    }

    private static function appendVary(string $value): void
    {
        $values = [];
        foreach (headers_list() as $header) {
            if (stripos($header, 'Vary:') === 0) {
                $values = array_merge($values, array_map('trim', explode(',', substr($header, 5))));
            }
        }
        $values[] = $value;
        header('Vary: ' . implode(', ', array_unique(array_filter($values))), true);
    }

    private static function hasResponseHeader(string $name): bool
    {
        foreach (headers_list() as $header) {
            if (stripos($header, $name . ':') === 0)
                return true;
        }
        return false;
    }

    /**
     * Set HTTP response headers for API responses.
     *
     * @param int $code HTTP status code (default is 200).
     * @param string|null $msg Custom message for the response (default is null).
     * @return array HTTP response information containing code and message.
     */
    public static function status(int $code = 200, ?string $msg = null)
    {
        $statusMessages = [
            100 => 'Continue',
            101 => 'Switching Protocols',
            102 => 'Processing (WebDAV)',
            103 => 'Early Hints',
            200 => 'OK',
            201 => 'Created',
            202 => 'Accepted',
            203 => 'Non-Authoritative Information',
            204 => 'No Content',
            205 => 'Reset Content',
            206 => 'Partial Content',
            207 => 'Multi-Status (WebDAV)',
            208 => 'Already Reported (WebDAV)',
            226 => 'IM Used',
            300 => 'Multiple Choices',
            301 => 'Moved Permanently',
            302 => 'Found',
            303 => 'See Other',
            304 => 'Not Modified',
            305 => 'Use Proxy',
            306 => 'Switch Proxy',
            307 => 'Temporary Redirect',
            308 => 'Permanent Redirect',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            402 => 'Payment Required',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            406 => 'Not Acceptable',
            407 => 'Proxy Authentication Required',
            408 => 'Request Timeout',
            409 => 'Conflict',
            410 => 'Gone',
            411 => 'Length Required',
            412 => 'Precondition Failed',
            413 => 'Payload Too Large',
            414 => 'URI Too Long',
            415 => 'Unsupported Media Type',
            416 => 'Range Not Satisfiable',
            417 => 'Expectation Failed',
            418 => 'I’m a Teapot',
            421 => 'Misdirected Request',
            422 => 'Unprocessable Entity (WebDAV)',
            423 => 'Locked (WebDAV)',
            424 => 'Failed Dependency (WebDAV)',
            425 => 'Too Early',
            426 => 'Upgrade Required',
            428 => 'Precondition Required',
            429 => 'Too Many Requests',
            431 => 'Request Header Fields Too Large',
            451 => 'Unavailable For Legal Reasons',
            500 => 'Internal Server Error',
            501 => 'Not Implemented',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
            504 => 'Gateway Timeout',
            505 => 'HTTP Version Not Supported',
            506 => 'Variant Also Negotiates',
            507 => 'Insufficient Storage (WebDAV)',
            508 => 'Loop Detected (WebDAV)',
            510 => 'Not Extended',
            511 => 'Network Authentication Required',
            520 => 'Web Server Is Returning an Unknown Error',
            521 => 'Web Server Is Down',
            522 => 'Connection Timed Out',
            523 => 'Origin Is Unreachable',
            524 => 'A Timeout Occurred',
            525 => 'SSL Handshake Failed',
            526 => 'Invalid SSL Certificate',
            527 => 'Railgun Error',
            530 => 'Site is Frozen',
            600 => 'Custom Network Error',
            601 => 'Service Dependency Failure',
            602 => 'Request Rate Exceeded',
            603 => 'Database Unavailable',
            604 => 'Configuration Error',
            605 => 'Service Overloaded',
            606 => 'Timeout Waiting for Response',
            607 => 'Service Restarting',
            608 => 'Quota Limit Exceeded',
            609 => 'API Limit Reached',
            610 => 'Unprocessable Input',
            611 => 'Session Expired',
            612 => 'Request Blocked',
            613 => 'Security Violation',
            614 => 'License Expired',
            615 => 'Feature Not Supported',
            616 => 'User Action Required',
            617 => 'Invalid Credentials',
            618 => 'Token Expired',
            619 => 'Content Moderation Failed',
            620 => 'Blocked by Firewall',
            621 => 'Resource Locked',
            622 => 'Policy Violation',
            623 => 'Resource Not Allowed',
            1000 => 'DNS Query Timeout',
            1001 => 'DNS Record Not Found',
            1002 => 'SSL Certificate Mismatch',
            1003 => 'Rate Limiting Error',
            1004 => 'Blocked IP Address',
            1005 => 'Invalid Request Parameter',
            1006 => 'Unsupported Encoding',
            1007 => 'Content Security Policy Violation',
            1008 => 'Unrecognized Method',
            1009 => 'Malformed Request Body',
            1010 => 'Service Upgrade Required',
            1011 => 'Request Suspended',
            1012 => 'Server is Shutting Down',
            1013 => 'Server Restart Required',
            1014 => 'Read-Only Mode',
            1015 => 'Resource Quarantine',
            1016 => 'Blocked by Admin Policy',
            1017 => 'Service Dependency Unavailable',
            1018 => 'Service Undergoing Maintenance',
            1019 => 'Deprecated Version',
            1020 => 'API Version Deprecated',
            1021 => 'Data Conflict Detected',
            1022 => 'Service Not Available',
            1023 => 'Maintenance Mode Enabled',
            1024 => 'Data Integrity Violation',
            1025 => 'Operation Not Supported',
            1026 => 'Service Temporarily Unavailable',
            1027 => 'Invalid Session ID',
            1028 => 'Database Connection Failed',
            1029 => 'Database Lock Timeout',
            1030 => 'Duplicate Entry Detected',
            1031 => 'Invalid Data Format',
            1032 => 'Unsupported File Type',
            1033 => 'Storage Quota Exceeded',
            1034 => 'Data Migration Required',
            1035 => 'Resource Unavailable',
            1036 => 'Request Timeout Exceeded',
            1037 => 'Service Out of Scope',
            1038 => 'Operation Not Allowed in Current State',
            1039 => 'Feature Disabled',
            1040 => 'Invalid Access Level',
            1041 => 'Unsupported Authorization Method',
            1042 => 'Unapproved Application',
            1043 => 'Session Timeout',
            1044 => 'Authentication Timeout',
            1045 => 'Permission Denied',
            1046 => 'Malformed Authorization Header',
            1047 => 'Insufficient Permissions',
            1048 => 'Rate Limit Exceeded',
            1049 => 'Resource Already Exists',
            1050 => 'Invalid API Key',
            1051 => 'Data Type Mismatch',
            1052 => 'Invalid Parameter Value',
            1053 => 'Missing Required Parameter',
            1054 => 'Operation Aborted',
            1055 => 'Invalid Username or Password',
            1056 => 'Expired Token',
            1057 => 'Redirect Loop Detected',
            1058 => 'Invalid URL',
            1059 => 'Invalid Format',
            1060 => 'Service Temporarily Paused',
            1061 => 'Server Maintenance in Progress',
            1062 => 'Resource Locked for Editing',
            1063 => 'Session Already Active',
            1064 => 'Invalid Resource State',
            1065 => 'Unexpected Server Error',
            1066 => 'Internal Configuration Error',
            1067 => 'Feature Under Development',
            1068 => 'User Not Found',
            1069 => 'User Account Locked',
            1070 => 'User Account Suspended',
            1071 => 'Invalid User Input',
            1072 => 'Timeout Waiting for Data',
            1073 => 'Untrusted Source Detected',
            1074 => 'Data Expired',
            1075 => 'Unexpected Error Occurred',
            1076 => 'Insufficient Resources',
            1077 => 'Unexpected API Response',
            1078 => 'Invalid Request Format',
            1079 => 'Access Restricted',
            1080 => 'Network Error Occurred',
            1081 => 'Protocol Error',
            1082 => 'Connection Refused',
            1083 => 'Network Congestion Detected',
            1084 => 'SSL Configuration Error',
            1085 => 'Request Could Not Be Processed',
            1086 => 'Data Validation Failed',
            1087 => 'Unrecognized Token',
            1088 => 'Custom Error Detected',
            1089 => 'Inconsistent Data Detected',
            1090 => 'Service Out of Order',
            1091 => 'Service Will Be Back Soon',
            1092 => 'User Account Not Verified',
            1093 => 'Precondition Not Met',
            1094 => 'Authorization Required',
            1095 => 'Rate Limiting Exceeded',
            1096 => 'Invalid Operation',
            1097 => 'Request Not Found',
            1098 => 'Feature Disabled by Admin',
            1099 => 'Invalid Token',
            1100 => 'Security Token Required',
            1101 => 'Internal API Error',
            1102 => 'Connection Timeout',
            1103 => 'System Error Detected',
            1104 => 'Application Error Detected',
            1105 => 'Duplicate Request',
            1106 => 'Concurrent Modification Error',
            1107 => 'Service Not Configured',
            1108 => 'Unable to Load Resource',
            1109 => 'Custom Rate Limit Exceeded',
            1110 => 'Invalid Operation for Current State',
            1111 => 'Maintenance Break Scheduled',
            1112 => 'Insufficient Access Rights',
            1113 => 'Custom Invalid Error',
            1114 => 'Data Retrieval Error',
            1115 => 'Invalid Request Header',
            1116 => 'Service Configuration Error',
            1117 => 'Configuration Not Loaded',
            1118 => 'Invalid Authentication Token',
            1119 => 'Invalid Session',
            1120 => 'Invalid OAuth Token',
            1121 => 'Unexpected Behavior Detected',
            1122 => 'Custom Feature Unavailable',
            1123 => 'Configuration In Progress',
            1124 => 'Data Format Error',
            1125 => 'Data Processing Error',
            1126 => 'API Rate Limit Exceeded',
            1127 => 'User Action Required',
            1128 => 'User Input Required',
            1129 => 'Temporary Block Applied',
            1130 => 'Resource Expired',
            1131 => 'Feature Not Available',
            1132 => 'Invalid State Transition',
            1133 => 'Resource Usage Limit Reached',
            1134 => 'Service Not Available Temporarily',
            1135 => 'Service Maintenance in Progress',
            1136 => 'Service Will Be Back Shortly',
            1137 => 'Custom Server Error',
            1138 => 'Temporary Service Error',
            1139 => 'Data Modification Not Allowed',
            1140 => 'Invalid Callback',
            1141 => 'Not Supported',
            1142 => 'Invalid Webhook',
            1143 => 'Rate Limit Reached for User',
            1144 => 'Unexpected API Behavior',
            1145 => 'Resource Already Used',
            1146 => 'Concurrent Request Limit Reached',
            1147 => 'Request Failed',
            1148 => 'Service Blocked',
            1149 => 'Server Not Available',
            1150 => 'Invalid Payment Method',
            1151 => 'Payment Required',
            1152 => 'Outdated Client Version',
            1153 => 'User Needs to Reauthorize',
            1154 => 'Feature Deprecated',
            1155 => 'Service Overload',
            1156 => 'Service Requiring Approval',
            1157 => 'Policy Update Required',
            1158 => 'Resource Not Created',
            1159 => 'Action Not Allowed',
            1160 => 'Task Queued',
            1161 => 'Data Not Found',
            1162 => 'Too Many Active Sessions',
            1163 => 'Session Needs Renewal',
            1164 => 'Timeout Expired',
            1165 => 'Connection Lost',
            1166 => 'Data Transmission Error',
            1167 => 'Service Lag Detected',
            1168 => 'Slow Network Detected',
            1169 => 'Network Latency Issue',
            1170 => 'Service Restarting',
            1171 => 'Configuration Change Pending',
            1172 => 'Database Migration Required',
            1173 => 'Resource Unavailable Temporarily',
            1174 => 'In Maintenance Mode',
            1175 => 'Legacy Feature Disabled',
            1176 => 'User Registration Required',
            1177 => 'Custom Server Message',
            1178 => 'Invalid Request Timeout',
            1179 => 'Unsupported Resource Type',
            1180 => 'User Banned',
            1181 => 'Not Acceptable',
            1182 => 'Custom Rate Limit Reached',
            1183 => 'Service Disruption',
            1184 => 'Service Capacity Reached',
            1185 => 'Data Access Denied',
            1186 => 'Rate Limit Exceeded for Application',
            1187 => 'Service Request Denied',
            1188 => 'Not Allowed',
            1189 => 'Invalid Content Type',
            1190 => 'Invalid Access Token',
            1191 => 'Untrusted Application',
            1192 => 'Invalid State',
            1193 => 'Invalid IP Address',
            1194 => 'Unknown Error Occurred',
            1195 => 'Invalid Resource Access',
            1196 => 'Configuration Conflict',
            1197 => 'Unverified User',
            1198 => 'User Verification Required',
            1199 => 'Insufficient Funds',
            1200 => 'Invalid Request Structure',
            1201 => 'Service Queued',
            1202 => 'Service Interruption',
            1203 => 'Action Blocked',
            1204 => 'Unexpected API Status',
            1205 => 'Internal Service Error',
            1206 => 'Malformed URL',
            1207 => 'Custom Action Failed',
            1208 => 'Request Body Too Large',
            1209 => 'Resource Not Configured',
            1210 => 'Invalid User ID',
            1211 => 'User Needs Action',
            1212 => 'Invalid Transaction ID',
            1213 => 'Invalid Parameter',
            1214 => 'Transaction Error',
            1215 => 'Payment Declined',
            1216 => 'API Not Responding',
            1217 => 'Feature Lockout',
            1218 => 'Invalid Session Token',
            1219 => 'Feature Unavailable',
            1220 => 'Feature Not Configured',
            1221 => 'Feature Blocked',
            1222 => 'Invalid Account',
            1223 => 'Service Validation Failed',
            1224 => 'User Session Expired',
            1225 => 'Invalid Login Attempt',
            1226 => 'Rate Limit Resetting',
            1227 => 'Service Needs Restart',
            1228 => 'Network Error Detected',
            1229 => 'User Has No Permissions',
            1230 => 'Resource Not Initialized',
            1231 => 'Service Will Be Back Soon',
            1232 => 'Service Temporary Suspension',
            1233 => 'Rate Limit Will Reset Soon',
            1234 => 'API Not Available',
            1235 => 'Service Not Responding',
            1236 => 'Invalid Resource ID',
            1237 => 'Invalid Resource State',
            1238 => 'Invalid Data Entry',
            1239 => 'Service Dependencies Not Met',
            1240 => 'Resource Locked for Editing',
            1241 => 'Resource Already Exists',
            1242 => 'Resource Already Deleted',
            1243 => 'Resource Currently Unavailable',
            1244 => 'Data Type Conflict',
            1245 => 'Invalid Content Structure',
            1246 => 'User Registration Incomplete',
            1247 => 'User Needs Verification',
            1248 => 'User Suspended',
            1249 => 'User Needs to Re-Authenticate',
            1250 => 'Service Restart Required',
            1251 => 'Action Not Permitted',
            1252 => 'Service Downtime',
            1253 => 'Service Request Failed',
            1254 => 'API Downtime',
            1255 => 'System Error Detected',
            1256 => 'Resource Lock Failed',
            1257 => 'Service Temporarily Down',
            1258 => 'Resource Not Updated',
            1259 => 'Action Queued',
            1260 => 'Data Update Failed',
            1261 => 'Connection Refused',
            1262 => 'Invalid Configuration',
            1263 => 'Database Update Failed',
            1264 => 'Database Write Failed',
            1265 => 'Feature Needs Approval',
            1266 => 'Access Control Error',
            1267 => 'Service Under Review',
            1268 => 'Configuration Conflict Detected',
            1269 => 'Invalid Permissions',
            1270 => 'Operation Cancelled',
            1271 => 'Operation Not Allowed',
            1272 => 'Custom User Error',
            1273 => 'Server Too Busy',
            1274 => 'Service Unresponsive',
            1275 => 'Invalid Web Request',
            1276 => 'Request Not Permitted',
            1277 => 'Request Denied',
            1278 => 'Invalid Application Request',
            1279 => 'Rate Limit Applied',
            1280 => 'Service Setup Required',
            1281 => 'Invalid API Credentials',
            1282 => 'API Blocked',
            1283 => 'Unauthorized Access Attempt',
            1284 => 'Operation Timed Out',
            1285 => 'Request Rejected',
            1286 => 'Invalid Application ID',
            1287 => 'Server Error Detected',
            1288 => 'Feature Requires Reconfiguration',
            1289 => 'Insufficient System Resources',
            1290 => 'Feature Not Available',
            1291 => 'User Privileges Insufficient',
            1292 => 'User Registration Required',
            1293 => 'Action Not Allowed in Current Context',
            1294 => 'Service Configuration Error',
            1295 => 'Network Configuration Error',
            1296 => 'Unsupported Action',
            1297 => 'Invalid Session State',
            1298 => 'Invalid API Version',
            1299 => 'Rate Limit Reached for User',
            1300 => 'Unrecognized Response',
            1301 => 'Unknown Service Error',
            1302 => 'Invalid Content Encoding',
            1303 => 'Unrecognized Token',
            1304 => 'Invalid Credentials Provided',
            1305 => 'Data Not Found for User',
            1306 => 'Custom Rate Limit Exceeded',
            1307 => 'Custom Error Message',
            1308 => 'Server Processing Error',
            1309 => 'Invalid Query Parameter',
            1310 => 'Feature Version Conflict',
            1311 => 'Service Timeout',
            1312 => 'User Permission Change Required',
            1313 => 'API Key Required',
            1314 => 'Unexpected Error Occurred',
            1315 => 'Custom Timeout Error',
            1316 => 'Invalid Request Method',
            1317 => 'Service Unavailable',
            1318 => 'Error Fetching Data',
            1319 => 'Service Configuration Conflict',
            1320 => 'Invalid User Action',
            1321 => 'Custom Response Error',
            1322 => 'Service Needs Restart',
            1323 => 'Request Already Processed',
            1324 => 'Custom API Error',
            1325 => 'User Account Locked',
            1326 => 'Request Timed Out',
            1327 => 'Resource Access Denied',
            1328 => 'API Rate Limit Exceeded',
            1329 => 'Service Under Maintenance',
            1330 => 'Invalid Update Request',
            1331 => 'Data Source Error',
            1332 => 'Database Connection Failed',
            1333 => 'Service Response Error',
            1334 => 'Invalid File Upload',
            1335 => 'Database Query Failed',
            1336 => 'File Not Found',
            1337 => 'Custom Authentication Error',
            1338 => 'Connection Timeout',
            1339 => 'Invalid Request Format',
            1340 => 'Database Read Error',
            1341 => 'Resource Unavailable',
            1342 => 'Data Update Error',
            1343 => 'Data Validation Error',
            1344 => 'Connection Lost',
            1345 => 'Feature Not Implemented',
            1346 => 'Unsupported Operation',
            1347 => 'User Permission Required',
            1348 => 'Invalid Service Status',
            1349 => 'User Account Disabled',
            1350 => 'User Account Inactive',
            1351 => 'Invalid Subscription',
            1352 => 'Service Blocked',
            1353 => 'Request Already Completed',
            1354 => 'Rate Limit Already Exceeded',
            1355 => 'Unknown User Error',
            1356 => 'Session Management Error',
            1357 => 'Data Sync Error',
            1358 => 'Configuration Load Error',
            1359 => 'Unknown Resource Error',
            1360 => 'Invalid Resource Token',
            1361 => 'Service Maintenance Required',
            1362 => 'User Needs to Refresh Session',
            1363 => 'User Token Expired',
            1364 => 'Invalid API Endpoint',
            1365 => 'Action Not Supported',
            1366 => 'Invalid Subscription Status',
            1367 => 'Unexpected Error Occurred',
            1368 => 'User Needs to Retry',
            1369 => 'Server Restart Required',
            1370 => 'Unsupported Request Format',
            1371 => 'Feature Lockdown',
            1372 => 'Server Configuration Error',
            1373 => 'Unknown Error',
            1374 => 'Resource Unavailable for Editing',
            1375 => 'Request Denied for User',
            1376 => 'User Account Verification Required',
            1377 => 'Invalid Authorization Code',
            1378 => 'Service Requires Maintenance',
            1379 => 'Service Update Required',
            1380 => 'User Needs to Log In Again',
            1381 => 'Rate Limit Warning',
            1382 => 'User Account Expired',
            1383 => 'Unexpected Server Behavior',
            1384 => 'Invalid Session Timeout',
            1385 => 'Operation Not Found',
            1386 => 'Request Blocked',
            1387 => 'Action Not Allowed',
            1388 => 'Service Overload Detected',
            1389 => 'Server Load Limit Exceeded',
            1390 => 'Invalid Configuration Setting',
            1391 => 'API Response Timeout',
            1392 => 'Custom Service Error',
            1393 => 'User Needs to Log In',
            1394 => 'Connection Error',
            1395 => 'Operation Not Permitted',
            1396 => 'Action Not Supported for User',
            1397 => 'User Permission Level Insufficient',
            1398 => 'Feature Disabled',
            1399 => 'Configuration Validation Error',
            1400 => 'Feature Not Accessible',
            1401 => 'Service Error Detected',
            1402 => 'Session State Error',
            1403 => 'Resource Conflict Detected',
            1404 => 'Invalid Token Provided',
            1405 => 'Database Access Denied',
            1406 => 'Service Configuration Required',
            1407 => 'Service Not Available Temporarily',
            1408 => 'Resource Update Error',
            1409 => 'User Not Authorized',
            1410 => 'User Account Needs Review',
            1411 => 'Custom Service Response Error',
            1412 => 'Service Call Failed',
            1413 => 'User Action Required for Access',
            1414 => 'Invalid User Input',
            1415 => 'Service Configuration Update Required',
            1416 => 'Invalid Account Status',
            1417 => 'User Session Blocked',
            1418 => 'Invalid Parameter Value',
            1419 => 'Custom Operation Error',
            1420 => 'Resource Unavailable for Action',
            1421 => 'Invalid API Key',
            1422 => 'Invalid Service Token',
            1423 => 'Invalid Account ID',
            1424 => 'Resource Not Active',
            1425 => 'Service Setup Required',
            1426 => 'User Registration Needed',
            1427 => 'Request Failed with Error',
            1428 => 'Invalid Authentication',
            1429 => 'Invalid API Request',
            1430 => 'Data Lock Error',
            1431 => 'Connection Timeout Error',
            1432 => 'Action Failed',
            1433 => 'User Permission Error',
            1434 => 'Resource Unavailable for Update',
            1435 => 'Invalid HTTP Method',
            1436 => 'Service Restart Required',
            1437 => 'Feature Request Denied',
            1438 => 'Invalid Service Identifier',
            1439 => 'Feature Not Available for User',
            1440 => 'Service Limit Reached',
            1441 => 'Unknown Error Code',
            1442 => 'Service Request Not Allowed',
            1443 => 'User Token Invalid',
            1444 => 'Invalid User Request',
            1445 => 'Service Blocked Temporarily',
            1446 => 'Configuration Validation Required',
            1447 => 'Invalid Resource Type',
            1448 => 'Service Blocked for User',
            1449 => 'Service Will Be Unavailable',
            1450 => 'Resource Access Denied',
            1451 => 'User Needs to Validate Account',
            1452 => 'Invalid Resource Action',
            1453 => 'User Needs to Re-Authenticate',
            1454 => 'Action Blocked for User',
            1455 => 'Invalid Webhook Token',
            1456 => 'Service Requires Attention',
            1457 => 'User Account Verification Needed',
            1458 => 'Service Temporarily Unavailable',
            1459 => 'Invalid Account Action',
            1460 => 'User Permission Change Required',
            1461 => 'Invalid API Method',
            1462 => 'Service Call Denied',
            1463 => 'Invalid Service Action',
            1464 => 'Service Request Timeout',
            1465 => 'Invalid URL Request',
            1466 => 'User Needs to Re-Log In',
            1467 => 'Service Requires Update',
            1468 => 'Server Error Occurred',
            1469 => 'User Account Locked Out',
            1470 => 'Resource Update Failed',
            1471 => 'Invalid Data Response',
            1472 => 'Request Not Processed',
            1473 => 'Invalid Client ID',
            1474 => 'Service Not Available',
            1475 => 'Server Error in Processing Request',
            1476 => 'Service Handling Error',
            1477 => 'User Needs to Accept Terms',
            1478 => 'Invalid Payment Request',
            1479 => 'Invalid Request URL',
            1480 => 'Service Access Denied',
            1481 => 'Service Error Detected',
            1482 => 'Request Body Invalid',
            1483 => 'Service Function Not Available',
            1484 => 'User Action Required for Authentication',
            1485 => 'Invalid Session Key',
            1486 => 'Server Communication Error',
            1487 => 'Service Setup Needed',
            1488 => 'Invalid Client Credentials',
            1489 => 'Feature Needs Attention',
            1490 => 'Service Request Error',
            1491 => 'Invalid Service Endpoint',
            1492 => 'Resource Not Found',
            1493 => 'Invalid Transaction',
            1494 => 'Service Blocked for Account',
            1495 => 'Configuration Error',
            1496 => 'Service Unavailable',
            1497 => 'Invalid URL Parameter',
            1498 => 'Invalid Request Context',
            1499 => 'Service Shutdown Detected',
        ];

        if ($msg === null || $msg === '') {
            $msg = $statusMessages[$code] ?? $statusMessages[200];
        } else {
            $msg = str_replace(["\r", "\n"], '', (string) $msg);
        }

        http_response_code($code);
        header("HTTP/1.1 $code $msg");

        return [
            'code' => $code,
            'message' => $msg,
        ];
    }

    /**
     * Set HTTP response headers for file downloads.
     *
     * @param string $name Filename of the file being downloaded.
     * @param int $length Length of the file being downloaded.
     */
    public static function file($name, $length)
    {
        $safeName = str_replace(['"', "\r", "\n"], '', basename((string) $name));
        if ($safeName === '') {
            $safeName = 'download';
        }
        header('Content-Description: File Transfer');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Expires: 0');
        header('Cache-Control: must-revalidate');
        header('Pragma: public');
        header('Content-Length: ' . max(0, (int) $length));
    }

    public static function liveMapHostInfo(): array
    {
        if (self::$liveMapHostInfo !== null)
            return self::$liveMapHostInfo;
        $serverIp = trim((string) ($_SERVER['SERVER_ADDR'] ?? $_SERVER['LOCAL_ADDR'] ?? ''));
        $host = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = preg_replace('/:\\d+$/', '', $host);
        $serverIsPublic = filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if (!$serverIsPublic && $host !== '' && filter_var($host, FILTER_VALIDATE_IP)) {
            $serverIp = $host;
        }
        if (!filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) && $host !== '' && function_exists('gethostbyname')) {
            $resolved = gethostbyname($host);
            if ($resolved !== $host)
                $serverIp = $resolved;
        }
        $info = [
            'hostIP' => filter_var($serverIp, FILTER_VALIDATE_IP) ? $serverIp : null,
            'hostLat' => null,
            'hostLon' => null,
            'hostCountryCode' => null,
            'hostCountry' => null,
            'hostCity' => null,
            'hostArea' => null,
            'hostIsp' => null,
            'hostOrg' => null,
            'hostAs' => null,
            'hostVpn' => null,
        ];
        $publicIp = filter_var($serverIp, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($publicIp) {
            $info['hostVpn'] = false;
            $context = stream_context_create(['http' => ['timeout' => 2, 'ignore_errors' => true, 'header' => "Accept: application/json\r\nUser-Agent: MyStack-PHRQ\r\n"]]);
            $decoded = null;
            foreach ([
                'https://ipapi.co/' . rawurlencode($publicIp) . '/json/',
                'https://ipwho.is/' . rawurlencode($publicIp),
            ] as $geoUrl) {
                $geo = @file_get_contents($geoUrl, false, $context);
                $candidate = is_string($geo) ? json_decode($geo, true) : null;
                if (is_array($candidate) && (($candidate['success'] ?? true) !== false)) {
                    $decoded = $candidate;
                    break;
                }
            }
            if (is_array($decoded)) {
                $connection = is_array($decoded['connection'] ?? null) ? $decoded['connection'] : [];
                $info['hostLat'] = isset($decoded['latitude']) && is_numeric($decoded['latitude']) ? (float) $decoded['latitude'] : null;
                $info['hostLon'] = isset($decoded['longitude']) && is_numeric($decoded['longitude']) ? (float) $decoded['longitude'] : null;
                $info['hostCountryCode'] = $decoded['country_code'] ?? null;
                $info['hostCountry'] = $decoded['country_name'] ?? ($decoded['country'] ?? null);
                $info['hostCity'] = $decoded['city'] ?? null;
                $info['hostArea'] = $decoded['region'] ?? ($decoded['region_name'] ?? null);
                $info['hostIsp'] = $decoded['org'] ?? ($connection['isp'] ?? null);
                $info['hostOrg'] = $decoded['org'] ?? ($connection['org'] ?? null);
                $info['hostAs'] = $decoded['asn'] ?? ($connection['asn'] ?? null);
                $info['hostVpn'] = isset($decoded['security']['vpn']) ? (bool) $decoded['security']['vpn'] : false;
            }
        }
        return self::$liveMapHostInfo = $info;
    }

    /**
     * Handle live map data collection and processing based on the request.
     *
     * This method collects footprint data from the current request and processes it,
     * unless the request matches an entry in the skip list. It limits the number of 
     * entries stored for the 'livemap' data type.
     *
     * @param string $type The type of the live map data or ui (default is 'ui'). 
     */
    public static function livemap(string $type = "ui") {
        $toSameOriginPath = static function (string $url): string {
            if (preg_match('#^https?://[^/]+(/.*)$#i', $url, $m)) {
                return $m[1];
            }
            return $url;
        };
        $lmAsset = static function (string $key, string $relFile, string $cdn) use ($toSameOriginPath): string {
            $localPath = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/') . '/src/' . ltrim($relFile, '/');
            if (is_file($localPath)) {
                return class_exists('DIR') && method_exists('DIR', 'link')
                    ? $toSameOriginPath((string) DIR::link($key, true))
                    : ((class_exists('PHCO') ? rtrim((string) PHCO::path(), '/') : '') . '/src/' . ltrim($relFile, '/'));
            }
            return $cdn;
        };
        $lmGlobeJs = htmlspecialchars($lmAsset('js:globe-gl.js', 'js/globe-gl.js', 'https://cdn.jsdelivr.net/npm/globe.gl'), ENT_QUOTES, 'UTF-8');
        $lmEarthImg = '';
        $lmSkyImg = '';
        $lmCountriesGzB64 = self::embeddedCountriesGzB64();
        $lmPlacesB64 = self::embeddedPlacesB64();
        ob_start();
        print <<<EOT
                <style>
                    #map {
                        position: relative;
                        top: 0;
                        left: 0;
                        width: 100%;
                        height: 100%;
                    }

                    .header,
                    .footer {
                        position: absolute;
                        width: calc(60% - 60px);
                        /* Keep this at 60% */
                        background: rgba(255, 255, 255, 0.02);
                        box-shadow: 0 4px 30px rgba(0, 0, 0, 0.1);
                        backdrop-filter: blur(2px);
                        -webkit-backdrop-filter: blur(2px);
                        color: white;
                        text-align: center;
                        padding: 10px;
                        z-index: 2;
                        /* Ensure the header is on top */
                    }

                    .header {
                        top: 0px;
                        /* Set some space from the top */
                        border-bottom: 1px solid rgba(255, 255, 255, 0.2);
                        color: white;
                        text-decoration: none;
                        font-weight: bold;
                        font-size: 18px;
                    }
                    .header a {
                        color: white;
                        text-decoration: none;
                        font-weight: bold;
                        font-size: 13px;
                    }

                    .footer {
                        bottom: 0px;
                        /* Set some space from the bottom */
                        display: flex;
                        justify-content: center;
                        border-top: 1px solid rgba(255, 255, 255, 0.2);
                    }

                    .color-palette {
                        width: auto;
                        display: flex;
                        justify-content: space-around;
                        align-content: center;
                        align-items: center;
                        flex-wrap: nowrap;
                        flex-direction: row;
                    }

                    .color-palette-item {
                        width: 20px;
                        height: 20px;
                        border-right: 1px solid rgba(255, 255, 255, 0.2);
                        border-radius: 5px;
                    }

                    .color-palette a {
                        padding-left: 5px;
                        padding-right: 8px;
                    }

                    .sidebar {
                        position: absolute;
                        left: 0;
                        width: 20%;
                        height: calc(100% - 100px);
                        background: rgba(255, 255, 255, 0.02);
                        box-shadow: 0 4px 30px rgba(0, 0, 0, 0.1);
                        backdrop-filter: blur(2px);
                        -webkit-backdrop-filter: blur(2px);
                        border-right: 1px solid rgba(255, 255, 255, 0.2);
                        color: white;
                        overflow-y: auto; /* Allow scrolling */
                        z-index: 2; /* Ensure the sidebar is on top */
                        padding: 10px;
                        margin-top: 41px;
                        margin-bottom: 40px;

                        /* Scrollbar styling for modern browsers */
                        scrollbar-width: thin; /* Sets scrollbar width (options: auto, thin, none) */
                        scrollbar-color: #484848bd #ffffff14; /* Thumb color #888, Track color #333 */
                        scroll-margin-right: 5px;
                    }

                    .details {
                        position: absolute;
                        /* top: 50px; Below the header */
                        right: 0;
                        width: 20%;
                        height: calc(100% - 100px);
                        /* Full height minus header and footer */
                        background: rgba(255, 255, 255, 0.02);
                        box-shadow: 0 4px 30px rgba(0, 0, 0, 0.1);
                        backdrop-filter: blur(2px);
                        -webkit-backdrop-filter: blur(2px);
                        border-left: 1px solid rgba(255, 255, 255, 0.2);
                        color: white;
                        overflow-y: auto;
                        /* Allow scrolling */
                        z-index: 2;
                        /* Ensure the details section is on top */
                        padding: 10px;
                        margin-top: 41px;
                        margin-bottom: 40px;
                        /* Scrollbar styling for modern browsers */
                        scrollbar-width: thin; /* Sets scrollbar width (options: auto, thin, none) */
                        scrollbar-color: #484848bd #ffffff14; /* Thumb color #888, Track color #333 */
                        scroll-margin-right: 5px;
                    }

                    .tooltip {
                        position: absolute;
                        background: rgba(255, 255, 255, 0.02);
                        box-shadow: 0 4px 30px rgba(0, 0, 0, 0.1);
                        backdrop-filter: blur(2px);
                        -webkit-backdrop-filter: blur(2px);
                        border: 1px solid rgba(255, 255, 255, 0.2);
                        color: white;
                        padding: 5px;
                        border-radius: 5px;
                        display: none;
                        /* Hidden by default */
                        z-index: 3;
                        /* Above everything else */
                    }

                    .attack-card {
                        background: rgba(255, 255, 255, 0.05);
                        border-radius: 8px;
                        padding: 10px;
                        margin-bottom: 10px;
                        color: white;
                        display: flex;
                        flex-direction: column;
                        border: 1px solid rgba(255, 255, 255, 0.2);
                        cursor: pointer; /* Change cursor to pointer */
                    }

                    .attack-header,
                    .attack-footer {
                        display: flex;
                        justify-content: space-between;
                        align-items: center;
                    }

                    .attack-country img {
                        width: 20px;
                        margin-right: 5px;
                    }

                    .attack-type {
                        background-color: #FF6347;
                        padding: 5px 10px;
                        border-radius: 12px;
                        color: white;
                        font-size: 12px;
                        text-transform: uppercase;
                    }

                    .attack-footer img {
                        width: 20px;
                        margin-right: 5px;
                    }

                    #attack-list {
                        padding-left: 0px;
                    }

                    .attack-body {
                        font-size: 14px;
                        margin-top: 8px;
                        margin-bottom: 8px;
                        display: flex;
                        flex-direction: row;
                        flex-wrap: nowrap;
                        align-items: center;
                        overflow-x: auto;
                        white-space: nowrap;
                        justify-content: space-between;
                        align-content: space-between;
                    }

                    #details-content {
                        font-size: 16px;
                    }
                    
                    #details-content strong, #details-content br {
                        font-weight: bold;
                        margin-top: 8px;
                        margin-bottom: 8px;
                        padding-top: 8px;
                        padding-bottom: 8px;
                    }

                    .details button, .modal button, #attack-list button {
                        background: rgba(255, 255, 255, 0.05);
                        border-radius: 8px;
                        padding: 10px;
                        margin-top: 10px;
                        color: white;
                        display: flex;
                        flex-direction: column;
                        border: 1px solid rgba(255, 255, 255, 0.2);
                        cursor: pointer; /* Change cursor to pointer */
                    }

                    /* Modal Styles */
                    .modal {
                        display: none;
                        position: fixed;
                        z-index: 10080;
                        top: var(--dt-hdr-h, 0px);
                        left: 0;
                        right: 0;
                        bottom: 0;
                        width: 100%;
                        height: calc(100vh - var(--dt-hdr-h, 0px));
                        height: calc(100dvh - var(--dt-hdr-h, 0px));
                        padding: 12px;
                        box-sizing: border-box;
                        background-color: rgba(2, 6, 23, 0.75);
                        backdrop-filter: blur(8px);
                        -webkit-backdrop-filter: blur(8px);
                        align-items: center;
                        justify-content: center;
                    }

                    /* Modal Content */
                    .modal-content {
                        position: relative;
                        top: auto;
                        left: auto;
                        transform: none;
                        background: #0b1220;
                        color: #e2e8f0;
                        padding: 0;
                        border: 1px solid #1e293b;
                        border-radius: 14px;
                        width: min(94vw, 560px);
                        max-width: calc(100vw - 24px);
                        max-height: 100%;
                        display: flex;
                        flex-direction: column;
                        overflow: hidden;
                        box-shadow: 0 24px 60px rgba(0, 0, 0, 0.65);
                        font-family: system-ui, -apple-system, sans-serif;
                    }

                    .lm-modal-head {
                        display: flex;
                        align-items: center;
                        justify-content: space-between;
                        gap: 12px;
                        padding: 14px 18px;
                        background: #0f172a;
                        border-bottom: 1px solid #1e293b;
                        flex: 0 0 auto;
                    }

                    .lm-modal-head h2 {
                        margin: 0;
                        font-size: 16px;
                        font-weight: 700;
                        color: #f8fafc;
                        display: flex;
                        align-items: center;
                        gap: 8px;
                    }

                    .close-btn {
                        background: transparent;
                        border: 1px solid #334155;
                        color: #94a3b8;
                        border-radius: 8px;
                        width: 32px;
                        height: 32px;
                        font-size: 20px;
                        line-height: 1;
                        display: inline-flex;
                        align-items: center;
                        justify-content: center;
                        cursor: pointer;
                        padding: 0;
                        margin: 0;
                        float: none;
                    }
                    .close-btn:hover { color: #f8fafc; border-color: #38bdf8; }

                    #settingsForm {
                        display: flex;
                        flex-direction: column;
                        flex: 1 1 auto;
                        min-height: 0;
                        overflow: hidden;
                        margin: 0;
                    }

                    .lm-settings-body {
                        flex: 1 1 auto;
                        min-height: 0;
                        padding: 16px 18px;
                        overflow-y: auto;
                        overflow-x: hidden;
                        scrollbar-width: thin;
                        scrollbar-color: #334155 transparent;
                    }

                    .lm-section-title {
                        font-size: 11px;
                        font-weight: 700;
                        text-transform: uppercase;
                        letter-spacing: .07em;
                        color: #38bdf8;
                        margin: 12px 0 8px;
                    }
                    .lm-section-title:first-child { margin-top: 0; }

                    .lm-grid {
                        display: grid;
                        grid-template-columns: repeat(2, minmax(0, 1fr));
                        gap: 10px 12px;
                    }

                    .lm-field {
                        display: flex;
                        flex-direction: column;
                        gap: 5px;
                        min-width: 0;
                        margin: 0;
                    }

                    .lm-field label {
                        font-size: 12px;
                        font-weight: 600;
                        color: #cbd5e1;
                    }

                    .lm-hint {
                        font-size: 11px;
                        color: #64748b;
                    }

                    #settingsForm select, #settingsForm input {
                        width: 100%;
                        min-width: 0;
                        box-sizing: border-box;
                        background-color: #090f1d;
                        color: #f8fafc;
                        border: 1px solid #334155;
                        border-radius: 8px;
                        padding: 8px 10px;
                        margin: 0;
                        font-size: 13px;
                        color-scheme: dark;
                    }
                    #settingsForm select:focus, #settingsForm input:focus {
                        outline: none;
                        border-color: #38bdf8;
                    }
                    #settingsForm select:disabled, #settingsForm input:disabled {
                        opacity: .5;
                        cursor: not-allowed;
                    }

                    .lm-modal-foot {
                        display: flex;
                        align-items: center;
                        justify-content: space-between;
                        gap: 10px;
                        flex-wrap: wrap;
                        padding: 12px 18px;
                        background: #0f172a;
                        border-top: 1px solid #1e293b;
                        flex: 0 0 auto;
                    }

                    #save-rp {
                        font-size: 12.5px;
                        font-weight: 600;
                        color: #34d399;
                        margin: 0;
                        min-height: 18px;
                    }

                    .lm-btn-row {
                        display: flex;
                        align-items: center;
                        gap: 8px;
                        flex-wrap: wrap;
                        margin-left: auto;
                    }

                    #settingsForm button {
                        display: inline-flex;
                        flex-direction: row;
                        align-items: center;
                        justify-content: center;
                        padding: 8px 14px;
                        margin: 0;
                        border-radius: 8px;
                        font-size: 13px;
                        font-weight: 600;
                        border: 1px solid #334155;
                        background: #1e293b;
                        color: #e2e8f0;
                        cursor: pointer;
                    }
                    #settingsForm button:hover { border-color: #38bdf8; color: #ffffff; }
                    #settingsForm #applySettings {
                        background: #0284c7;
                        border-color: #0284c7;
                        color: #ffffff;
                    }
                    #settingsForm #applySettings:hover { background: #0369a1; }

                    #live-status { display:inline-block; margin-left:10px; color:#9ee7ff; font-size:12px; font-weight:600; }
                    @media (max-width:900px) {
                        .header,.footer { left:10px; width:calc(100% - 20px); }
                        .sidebar,.details { width:calc(100% - 20px); left:10px; right:auto; padding:8px; }
                        .sidebar { height:26%; margin-top:42px; }
                        .details { height:24%; bottom:42px; margin:0; }
                        .footer { padding:7px; overflow-x:auto; justify-content:flex-start; }
                        .color-palette { min-width:max-content; justify-content:flex-start; gap:4px; }
                    }
                    @media (max-width:640px) {
                        .lm-grid { grid-template-columns: 1fr; }
                    }
                    @media (max-width:560px) {
                        .header { font-size:14px; padding:8px; }
                        .header a { font-size:12px; }
                        #gset { display:inline-block; padding:4px 7px; border:1px solid #ffffff44; border-radius:5px; }
                        .sidebar { height:30%; }
                        .details { height:28%; }
                        .attack-card { padding:8px; margin-bottom:7px; }
                        .attack-body { gap:7px; font-size:12px; }
                        .lm-settings-body { padding: 12px 14px; }
                        .lm-modal-head, .lm-modal-foot { padding: 10px 14px; }
                        .lm-modal-foot { flex-direction: column; align-items: stretch; }
                        .lm-btn-row { margin-left: 0; width: 100%; }
                        #settingsForm button { flex: 1 1 calc(50% - 4px); }
                    }

                </style>
                <script src="{$lmGlobeJs}"></script>
                <script>
                    // List of replacements for unwanted characters
                    const replacements = {
                        '+': '--',
                        '/': '__',
                        '=': '..',
                        '\'': '~~',
                        '"': '!!',
                        '`': '||',
                        "'": '**',
                        ' ': '%%',
                    };

                    // Reverse mapping for decoding
                    const reverseReplacements = Object.fromEntries(Object.entries(replacements).map(([key, value]) => [value, key]));

                    /**
                     * Compress and encode an object to a safe base64-like format.
                     * @param {Object} obj - The input object to be encoded.
                     * @returns {String} - Encoded and safe base64 string.
                     */
                    function encodeObjectToBase64(object) {
                        const jsonString = JSON.stringify(object);
                        const uriEncodedString = encodeURIComponent(jsonString);
                        return uriEncodedString;
                    }

                    /**
                     * Decode and decompress a safe base64-like format back to an object.
                     * @param {String} base64String - The encoded string.
                     * @returns {Object} - Decoded object.
                     */
                    function decodeBase64ToObject(base64String) {
                        const uriDecodedString = decodeURIComponent(base64String);
                        return JSON.parse(uriDecodedString);
                    }

                </script>

            <body>
                <div class="header"><a href="https://github.com/mystack-framework" target="_blank">🟢 Traffic Map (PHRQ)</a><a id="gset" style="cursor: pointer; margin-left: 5px;">⚙️Settings</a></div>
                <div id="map"></div>
                <div class="sidebar" id="live-attacks">
                    <h3>Live Request</h3>
                    <ul id="attack-list"></ul>
                </div>
                <div class="details" id="attack-details">
                    <h3>Request Details</h3>
                    <p id="details-content">Select a request to view details.</p>
                </div>
                <div class="footer">
                    <div class="color-palette" id="color-palette">
                    <div class="color-palette-item" style="background-color: #FF1493;"></div><a>GET</a>
                    <div class="color-palette-item" style="background-color: #0125d5;"></div><a>POST</a>
                    <div class="color-palette-item" style="background-color: #1eb621;"></div><a>PUT</a>
                    <div class="color-palette-item" style="background-color: #c4c420;"></div><a>PATCH</a>
                    <div class="color-palette-item" style="background-color: #ba0000;"></div><a>DELETE</a>
                    <div class="color-palette-item" style="background-color: #8A2BE2;"></div><a>HEAD</a>
                    <div class="color-palette-item" style="background-color: #21a9b7;"></div><a>OPTIONS</a>
                    <div class="color-palette-item" style="background-color: #FF6347;"></div><a>CUSTOM</a>
                    <svg viewBox="-4 0 36 36" height="20" width="20" style="fill: #4682B4;"> <path d="M14,0 C21.732,0 28,5.641 28,12.6 C28,23.963 14,36 14,36 C14,36 0,24.064 0,12.6 C0,5.641 6.268,0 14,0 Z"></path><circle fill="black" cx="14" cy="14" r="7"></circle></svg><a>HOST</a>
                    <svg viewBox="-4 0 36 36" height="20" width="20" style="fill: #FF4500;"> <path d="M14,0 C21.732,0 28,5.641 28,12.6 C28,23.963 14,36 14,36 C14,36 0,24.064 0,12.6 C0,5.641 6.268,0 14,0 Z"></path><circle fill="black" cx="14" cy="14" r="7"></circle></svg><a>CLIENT</a>
                    </div>
                </div>
                <!-- Popup Modal Structure -->
                <div id="settingsModal" class="modal" role="dialog" aria-modal="true" aria-labelledby="lm-settings-title">
                    <div class="modal-content">
                        <div class="lm-modal-head">
                            <h2 id="lm-settings-title">⚙️ LiveMap Settings</h2>
                            <button type="button" class="close-btn" aria-label="Close settings">&times;</button>
                        </div>

                        <form id="settingsForm">
                            <div class="lm-settings-body">
                                <div class="lm-section-title">Performance &amp; Rendering (CPU / GPU / RAM)</div>
                                <div class="lm-grid">
                                    <div class="lm-field">
                                        <label for="performanceMode">Render Preset</label>
                                        <select id="performanceMode">
                                            <option value="high">High (Full 3D + Atmosphere)</option>
                                            <option value="balanced" selected>Balanced (Recommended)</option>
                                            <option value="low">Low / Eco (Min CPU/GPU/RAM)</option>
                                        </select>
                                    </div>
                                    <div class="lm-field">
                                        <label for="powerSaving">Power Saving Mode</label>
                                        <select id="powerSaving">
                                            <option value="false" selected>Off</option>
                                            <option value="true">On (Pause Heavy Effects)</option>
                                        </select>
                                    </div>
                                    <div class="lm-field">
                                        <label for="resolution">Resolution Scale (0.25–2.0)</label>
                                        <input type="number" id="resolution" min="0.25" max="2" step="0.05" value="1">
                                    </div>
                                    <div class="lm-field">
                                        <label for="pauseBackground">Auto-Pause When Inactive</label>
                                        <select id="pauseBackground">
                                            <option value="true" selected>On (Save CPU/GPU)</option>
                                            <option value="false">Off</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="lm-section-title">Map Layers &amp; Animation</div>
                                <div class="lm-grid">
                                    <div class="lm-field">
                                        <label for="animationMode">Auto Rotation</label>
                                        <select id="animationMode">
                                            <option value="true" selected>On</option>
                                            <option value="false">Off</option>
                                        </select>
                                    </div>
                                    <div class="lm-field">
                                        <label for="animationSpeed">Rotation Speed (0–5)</label>
                                        <input type="number" id="animationSpeed" min="0" max="5" step="0.1" value="0.5">
                                    </div>
                                    <div class="lm-field">
                                        <label for="ground">Earth Surface &amp; Sky</label>
                                        <select id="ground">
                                            <option value="true" selected>Show</option>
                                            <option value="false">Hide (Fastest)</option>
                                        </select>
                                    </div>
                                    <div class="lm-field">
                                        <label for="country">Country Borders</label>
                                        <select id="country">
                                            <option value="true" selected>Show</option>
                                            <option value="false">Hide</option>
                                        </select>
                                    </div>
                                    <div class="lm-field">
                                        <label for="landmark">City Landmarks</label>
                                        <select id="landmark">
                                            <option value="true" selected>Show</option>
                                            <option value="false">Hide</option>
                                        </select>
                                    </div>
                                    <div class="lm-field">
                                        <label for="focusMode">Auto Focus on Traffic</label>
                                        <select id="focusMode">
                                            <option value="true" selected>On</option>
                                            <option value="false">Off</option>
                                        </select>
                                    </div>
                                </div>

                                <div class="lm-section-title">Polling &amp; Memory Limits</div>
                                <div class="lm-grid">
                                    <div class="lm-field">
                                        <label for="refreshment">Refresh Interval (ms)</label>
                                        <input type="number" id="refreshment" min="1000" max="60000" step="500" value="10000">
                                    </div>
                                    <div class="lm-field">
                                        <label for="viewTime">Arc Display Time (sec)</label>
                                        <input type="number" id="viewTime" min="2" max="30" step="1" value="5">
                                    </div>
                                    <div class="lm-field">
                                        <label for="maxArcs">Max Concurrent Arcs</label>
                                        <input type="number" id="maxArcs" min="5" max="150" step="5" value="40">
                                    </div>
                                </div>
                            </div>

                            <div class="lm-modal-foot">
                                <span id="save-rp" role="status" aria-live="polite"></span>
                                <div class="lm-btn-row">
                                    <button type="button" id="applySettings">Apply</button>
                                    <button type="button" id="resetSettings">Reset</button>
                                    <button type="button" id="reloadMapBtn">Reload</button>
                                    <button type="button" id="closeModal-btn">Close</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
                <div class="tooltip" id="tooltip"></div>
                <script>
                    const defaultSettings = {
                        performanceMode: 'balanced',
                        powerSaving: false,
                        resolution: 1,
                        pauseBackground: true,
                        animationMode: true,
                        animationSpeed: 0.5,
                        ground: true,
                        country: true,
                        landmark: true,
                        focusMode: true,
                        refreshment: 10000,
                        viewTime: 5000,
                        maxArcs: 40
                    };

                    const powerSaveSettings = {
                        performanceMode: 'low',
                        powerSaving: true,
                        resolution: 0.6,
                        pauseBackground: true,
                        animationMode: false,
                        animationSpeed: 0,
                        ground: false,
                        country: false,
                        landmark: false,
                        focusMode: false,
                        refreshment: 15000,
                        viewTime: 4000,
                        maxArcs: 15
                    };

                    const SETTINGS_STORAGE_KEY = 'phrq_livemap_settings';
                    const settingsModal = document.getElementById("settingsModal");
                    const gsetButton = document.getElementById("gset");
                    const closeBtn = document.querySelector("#settingsModal .close-btn");
                    const saveStatusEl = document.getElementById("save-rp");
                    const liveStatus = document.getElementById('live-status') || (() => {
                        const status = document.createElement('span');
                        status.id = 'live-status';
                        status.setAttribute('role', 'status');
                        status.setAttribute('aria-live', 'polite');
                        status.textContent = 'Connecting…';
                        document.querySelector('.header')?.appendChild(status);
                        return status;
                    })();
                    const setLiveStatus = (message, state = 'ok') => {
                        if (liveStatus) { liveStatus.textContent = message; liveStatus.dataset.state = state; }
                    };

                    function openSettingsModal() {
                        populateSettingsForm(loadSettings());
                        if (saveStatusEl) saveStatusEl.textContent = '';
                        settingsModal.style.display = "flex";
                    }
                    function closeSettingsModal() {
                        settingsModal.style.display = "none";
                    }

                    if (gsetButton) gsetButton.onclick = openSettingsModal;
                    if (closeBtn) closeBtn.onclick = closeSettingsModal;
                    const closeFooterBtn = document.getElementById("closeModal-btn");
                    if (closeFooterBtn) closeFooterBtn.onclick = closeSettingsModal;
                    const reloadBtn = document.getElementById("reloadMapBtn");
                    if (reloadBtn) reloadBtn.onclick = () => location.reload();

                    window.addEventListener('click', (event) => {
                        if (event.target === settingsModal) closeSettingsModal();
                    });
                    document.addEventListener('keydown', (event) => {
                        if (event.key === 'Escape' && settingsModal.style.display === 'flex') closeSettingsModal();
                    });

                    function sanitizeSettings(raw) {
                        const s = { ...defaultSettings, ...(raw && typeof raw === 'object' ? raw : {}) };
                        s.performanceMode = ['high', 'balanced', 'low'].includes(s.performanceMode) ? s.performanceMode : 'balanced';
                        s.powerSaving = Boolean(s.powerSaving);
                        s.resolution = Math.max(0.25, Math.min(2, Number(s.resolution) || 1));
                        s.pauseBackground = s.pauseBackground !== false;
                        s.animationMode = Boolean(s.animationMode);
                        s.animationSpeed = Math.max(0, Math.min(5, Number(s.animationSpeed) || 0));
                        s.ground = Boolean(s.ground);
                        s.country = Boolean(s.country);
                        s.landmark = Boolean(s.landmark);
                        s.focusMode = Boolean(s.focusMode);
                        s.refreshment = Math.max(1000, Math.min(60000, parseInt(s.refreshment, 10) || 10000));
                        s.viewTime = Math.max(2000, Math.min(30000, parseInt(s.viewTime, 10) || 5000));
                        s.maxArcs = Math.max(5, Math.min(150, parseInt(s.maxArcs, 10) || 40));
                        return s;
                    }

                    function saveSettings(settings) {
                        const clean = sanitizeSettings(settings);
                        try { localStorage.setItem(SETTINGS_STORAGE_KEY, JSON.stringify(clean)); } catch (_) {}
                        try { document.cookie = `globeSettings=\${encodeURIComponent(JSON.stringify(clean))}; path=/; SameSite=Lax`; } catch (_) {}
                        return clean;
                    }

                    function loadSettings() {
                        try {
                            const ls = localStorage.getItem(SETTINGS_STORAGE_KEY);
                            if (ls) return sanitizeSettings(JSON.parse(ls));
                        } catch (_) {}
                        const cookieData = document.cookie.split('; ').find(row => row.startsWith('globeSettings='));
                        if (!cookieData) return { ...defaultSettings };
                        try {
                            const raw = cookieData.substring(cookieData.indexOf('=') + 1);
                            const decoded = raw.startsWith('%7B') ? decodeURIComponent(raw) : raw;
                            return sanitizeSettings(JSON.parse(decoded));
                        } catch (_) {
                            return { ...defaultSettings };
                        }
                    }

                    function getCurrentSettings() {
                        return sanitizeSettings({
                            performanceMode: document.getElementById("performanceMode").value,
                            powerSaving: document.getElementById("powerSaving").value === "true",
                            resolution: parseFloat(document.getElementById("resolution").value),
                            pauseBackground: document.getElementById("pauseBackground").value === "true",
                            animationMode: document.getElementById("animationMode").value === "true",
                            animationSpeed: parseFloat(document.getElementById("animationSpeed").value),
                            ground: document.getElementById("ground").value === "true",
                            country: document.getElementById("country").value === "true",
                            landmark: document.getElementById("landmark").value === "true",
                            focusMode: document.getElementById("focusMode").value === "true",
                            refreshment: parseInt(document.getElementById("refreshment").value, 10),
                            viewTime: (parseInt(document.getElementById("viewTime").value, 10) || 5) * 1000,
                            maxArcs: parseInt(document.getElementById("maxArcs").value, 10)
                        });
                    }

                    function populateSettingsForm(settings) {
                        const s = sanitizeSettings(settings);
                        document.getElementById("performanceMode").value = s.performanceMode;
                        document.getElementById("powerSaving").value = String(s.powerSaving);
                        document.getElementById("resolution").value = s.resolution;
                        document.getElementById("pauseBackground").value = String(s.pauseBackground);
                        document.getElementById("animationMode").value = String(s.animationMode);
                        document.getElementById("animationSpeed").value = s.animationSpeed;
                        document.getElementById("ground").value = String(s.ground);
                        document.getElementById("country").value = String(s.country);
                        document.getElementById("landmark").value = String(s.landmark);
                        document.getElementById("focusMode").value = String(s.focusMode);
                        document.getElementById("refreshment").value = s.refreshment;
                        document.getElementById("viewTime").value = Math.round(s.viewTime / 1000);
                        document.getElementById("maxArcs").value = s.maxArcs;
                        togglePowerSaving(s.powerSaving);
                    }

                    function togglePowerSaving(isPowerSaving) {
                        const inputs = document.querySelectorAll('#settingsForm input, #settingsForm select');
                        inputs.forEach(input => {
                            if (input.id !== 'powerSaving') {
                                input.disabled = isPowerSaving;
                            }
                        });
                    }

                    document.getElementById("performanceMode").addEventListener("change", (event) => {
                        const mode = event.target.value;
                        if (mode === 'high') {
                            populateSettingsForm({ ...getCurrentSettings(), performanceMode: 'high', powerSaving: false, resolution: Math.min(2, window.devicePixelRatio || 1.5), ground: true, country: true, landmark: true, maxArcs: 80 });
                        } else if (mode === 'balanced') {
                            populateSettingsForm({ ...getCurrentSettings(), performanceMode: 'balanced', powerSaving: false, resolution: 1, ground: true, country: true, landmark: false, maxArcs: 40 });
                        } else if (mode === 'low') {
                            populateSettingsForm({ ...getCurrentSettings(), performanceMode: 'low', powerSaving: false, resolution: 0.65, ground: false, country: false, landmark: false, animationMode: false, maxArcs: 15 });
                        }
                    });

                    document.getElementById("powerSaving").addEventListener("change", (event) => {
                        const isPowerSaving = event.target.value === "true";
                        if (isPowerSaving) {
                            populateSettingsForm(powerSaveSettings);
                        } else {
                            const restored = { ...loadSettings(), powerSaving: false };
                            if (restored.performanceMode === 'low') restored.performanceMode = 'balanced';
                            populateSettingsForm(restored);
                        }
                    });

                    let applyRuntimeSettings = () => {};

                    document.getElementById("applySettings").onclick = () => {
                        const raw = document.getElementById("powerSaving").value === "true" ? powerSaveSettings : getCurrentSettings();
                        const saved = saveSettings(raw);
                        populateSettingsForm(saved);
                        applyRuntimeSettings(saved);
                        if (saveStatusEl) {
                            saveStatusEl.textContent = '✓ Settings applied cleanly';
                            setTimeout(() => { saveStatusEl.textContent = ''; }, 2500);
                        }
                    };

                    document.getElementById("resetSettings").onclick = () => {
                        const saved = saveSettings(defaultSettings);
                        populateSettingsForm(saved);
                        applyRuntimeSettings(saved);
                        if (saveStatusEl) {
                            saveStatusEl.textContent = '↺ Reset to defaults';
                            setTimeout(() => { saveStatusEl.textContent = ''; }, 2500);
                        }
                    };

                    populateSettingsForm(loadSettings());



                    // Function to get color by HTTP method
                    function getColor(method) {
                        const methodColors = {
                            'GET': '#FF1493',
                            'POST': '#0125d5',
                            'PUT': '#1eb621',
                            'PATCH': '#c4c420',
                            'DELETE': '#ba0000',
                            'HEAD': '#8A2BE2',
                            'OPTIONS': '#21a9b7',
                            'CUSTOM': '#FF6347'
                        };

                        return methodColors[method.toUpperCase()] || '#FF6347';
                    }

                    // Define fixed colors for client-side and host-side markers
                    const clientColor = '#FF4500'; // Example: Client marker color (Orange)
                    const hostColor = '#4682B4'; // Example: Host marker color (Steel Blue)

                    const markerSvg = `<svg viewBox="-4 0 36 36">
                            <path fill="currentColor" d="M14,0 C21.732,0 28,5.641 28,12.6 C28,23.963 14,36 14,36 C14,36 0,24.064 0,12.6 C0,5.641 6.268,0 14,0 Z"></path>
                            <circle fill="black" cx="14" cy="14" r="7"></circle>
                        </svg>`;

                    if (typeof window.Globe !== 'function') {
                        setLiveStatus('Map library was blocked or unavailable', 'error');
                        const mapNode = document.getElementById('map');
                        if (mapNode) mapNode.innerHTML = '<div style="display:grid;place-items:center;height:100%;padding:24px;color:#fecaca;text-align:center">Live map library could not be loaded. Check the CDN/CSP configuration.</div>';
                    } else {
                    const LM_EARTH_IMG = '{$lmEarthImg}';
                    const LM_SKY_IMG = '{$lmSkyImg}';
                    const LM_COUNTRIES_GZ_B64 = '{$lmCountriesGzB64}';
                    const LM_PLACES_B64 = '{$lmPlacesB64}';
                    let cachedCountries = null;
                    let cachedPlaces = null;
                    let countriesFetchPromise = null;
                    let placesFetchPromise = null;
                    let proceduralEarthImg = null;
                    let proceduralSkyImg = null;

                    function createProceduralSkyTexture() {
                        try {
                            const c = document.createElement('canvas');
                            c.width = 1024;
                            c.height = 1024;
                            const ctx = c.getContext('2d');
                            const bg = ctx.createRadialGradient(512, 460, 40, 512, 512, 740);
                            bg.addColorStop(0, '#0c162d');
                            bg.addColorStop(0.55, '#050a18');
                            bg.addColorStop(1, '#02040a');
                            ctx.fillStyle = bg;
                            ctx.fillRect(0, 0, 1024, 1024);
                            let seed = 1337;
                            const rand = () => { seed = (seed * 16807) % 2147483647; return (seed - 1) / 2147483646; };
                            for (let i = 0; i < 420; i++) {
                                const x = rand() * 1024;
                                const y = rand() * 1024;
                                const r = rand() < 0.08 ? 1.5 : (rand() < 0.35 ? 1.0 : 0.6);
                                const a = 0.25 + rand() * 0.75;
                                ctx.fillStyle = rand() < 0.12
                                    ? `rgba(125,211,252,\${a.toFixed(2)})`
                                    : (rand() < 0.1 ? `rgba(253,224,71,\${a.toFixed(2)})` : `rgba(248,250,252,\${a.toFixed(2)})`);
                                ctx.beginPath();
                                ctx.arc(x, y, r, 0, Math.PI * 2);
                                ctx.fill();
                            }
                            return c.toDataURL('image/png');
                        } catch (_) {
                            return "data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20512%20512%22%3E%3Crect%20width%3D%22512%22%20height%3D%22512%22%20fill%3D%22%23030712%22%2F%3E%3C%2Fsvg%3E";
                        }
                    }

                    function createProceduralEarthTexture(countries, places) {
                        try {
                            const w = 1024, h = 512;
                            const c = document.createElement('canvas');
                            c.width = w;
                            c.height = h;
                            const ctx = c.getContext('2d');
                            const ocean = ctx.createLinearGradient(0, 0, 0, h);
                            ocean.addColorStop(0, '#040b18');
                            ocean.addColorStop(0.5, '#07152b');
                            ocean.addColorStop(1, '#040b18');
                            ctx.fillStyle = ocean;
                            ctx.fillRect(0, 0, w, h);

                            ctx.strokeStyle = 'rgba(56, 189, 248, 0.09)';
                            ctx.lineWidth = 0.75;
                            for (let lon = -150; lon <= 180; lon += 30) {
                                const x = ((lon + 180) / 360) * w;
                                ctx.beginPath(); ctx.moveTo(x, 0); ctx.lineTo(x, h); ctx.stroke();
                            }
                            for (let lat = -60; lat <= 60; lat += 30) {
                                const y = ((90 - lat) / 180) * h;
                                ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(w, y); ctx.stroke();
                            }

                            if (countries && Array.isArray(countries.features)) {
                                const drawRing = (ring) => {
                                    if (!Array.isArray(ring) || ring.length < 2) return;
                                    ctx.moveTo(((ring[0][0] + 180) / 360) * w, ((90 - ring[0][1]) / 180) * h);
                                    for (let i = 1; i < ring.length; i++) {
                                        const prevLon = ring[i - 1][0];
                                        const lon = ring[i][0];
                                        const x = ((lon + 180) / 360) * w;
                                        const y = ((90 - ring[i][1]) / 180) * h;
                                        if (Math.abs(lon - prevLon) > 180) ctx.moveTo(x, y);
                                        else ctx.lineTo(x, y);
                                    }
                                };
                                ctx.fillStyle = '#0f172a';
                                ctx.strokeStyle = 'rgba(56, 189, 248, 0.28)';
                                ctx.lineWidth = 1;
                                ctx.beginPath();
                                countries.features.forEach(f => {
                                    const g = f && f.geometry;
                                    if (!g || !g.coordinates) return;
                                    if (g.type === 'Polygon') g.coordinates.forEach(drawRing);
                                    else if (g.type === 'MultiPolygon') g.coordinates.forEach(poly => poly.forEach(drawRing));
                                });
                                ctx.fill('evenodd');
                                ctx.stroke();
                            }

                            if (places && Array.isArray(places.features)) {
                                places.features.forEach(f => {
                                    const p = f && f.properties;
                                    if (!p || typeof p.longitude !== 'number' || typeof p.latitude !== 'number') return;
                                    const x = ((p.longitude + 180) / 360) * w;
                                    const y = ((90 - p.latitude) / 180) * h;
                                    ctx.fillStyle = 'rgba(251, 191, 36, 0.75)';
                                    ctx.beginPath(); ctx.arc(x, y, 1.3, 0, Math.PI * 2); ctx.fill();
                                    ctx.fillStyle = 'rgba(251, 191, 36, 0.16)';
                                    ctx.beginPath(); ctx.arc(x, y, 4.2, 0, Math.PI * 2); ctx.fill();
                                });
                            }
                            return c.toDataURL('image/png');
                        } catch (_) {
                            return "data:image/svg+xml,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20viewBox%3D%220%200%20512%20256%22%3E%3Crect%20width%3D%22512%22%20height%3D%22256%22%20fill%3D%22%2307152b%22%2F%3E%3C%2Fsvg%3E";
                        }
                    }

                    const getEarthImg = () => LM_EARTH_IMG || (proceduralEarthImg || (proceduralEarthImg = createProceduralEarthTexture(cachedCountries, cachedPlaces)));
                    const getSkyImg = () => LM_SKY_IMG || (proceduralSkyImg || (proceduralSkyImg = createProceduralSkyTexture()));

                    const mapNode = document.getElementById('map');
                    const map = Globe()
                        .globeImageUrl(getEarthImg())
                        .bumpImageUrl(null)
                        .backgroundImageUrl(getSkyImg())
                        .arcColor('color')
                        .arcStroke(0.8)
                        .arcDashLength(0.6)
                        .arcDashGap(0.05)
                        .arcDashAnimateTime(() => Math.random() * 4000 + 200)
                        .arcStartLat('startLat')
                        .arcStartLng('startLng')
                        .arcEndLat('endLat')
                        .arcEndLng('endLng')
                        (mapNode);

                    // Control the zoom (min and max distance)
                    const controls = map.controls();
                    controls.minDistance = 250;
                    controls.maxDistance = 450;

                    function fitGlobeViewport(recalcAltitude = true) {
                        if (!mapNode) return;
                        const w = mapNode.clientWidth;
                        const h = mapNode.clientHeight;
                        if (w <= 0 || h <= 0) return;

                        map.width(w).height(h);

                        const mapRect = mapNode.getBoundingClientRect();
                        let left = mapRect.left;
                        let right = mapRect.right;
                        let top = mapRect.top;
                        let bottom = mapRect.bottom;

                        const scope = mapNode.parentElement || document;
                        const sbEl = scope.querySelector('.sidebar');
                        const dtEl = scope.querySelector('.details');
                        const hdrEl = scope.querySelector('.header');
                        const ftrEl = scope.querySelector('.footer');
                        const shellHdrEl = document.getElementById('phmo-dt-header');

                        if (sbEl) {
                            const r = sbEl.getBoundingClientRect();
                            if (r.width > 0 && r.width < mapRect.width * 0.45 && r.height > mapRect.height * 0.45 && r.right > left && r.left < mapRect.left + mapRect.width * 0.4) {
                                left = Math.max(left, r.right);
                            }
                        }
                        if (dtEl) {
                            const r = dtEl.getBoundingClientRect();
                            if (r.width > 0 && r.width < mapRect.width * 0.45 && r.height > mapRect.height * 0.45 && r.left < right && r.right > mapRect.right - mapRect.width * 0.4) {
                                right = Math.min(right, r.left);
                            }
                        }
                        [shellHdrEl, hdrEl].forEach(el => {
                            if (!el) return;
                            const r = el.getBoundingClientRect();
                            if (r.height > 0 && r.bottom > top && r.top < mapRect.top + mapRect.height * 0.4 && r.height < mapRect.height * 0.45) {
                                top = Math.max(top, r.bottom);
                            }
                        });
                        if (ftrEl) {
                            const r = ftrEl.getBoundingClientRect();
                            if (r.height > 0 && r.top < bottom && r.bottom > mapRect.bottom - mapRect.height * 0.4 && r.height < mapRect.height * 0.45) {
                                bottom = Math.min(bottom, r.top);
                            }
                        }

                        const availW = Math.max(140, right - left - 16);
                        const availH = Math.max(140, bottom - top - 16);
                        const targetPx = Math.max(120, Math.min(availW, availH) * 0.80);

                        const cam = typeof map.camera === 'function' ? map.camera() : null;
                        const fov = cam && cam.fov ? cam.fov : 50;
                        const tanHalf = Math.tan((fov * Math.PI) / 360);
                        const R = 100;
                        const dist = (R * h) / (targetPx * tanHalf);
                        const altitude = Math.max(0.75, Math.min(5.5, (dist / R) - 1));

                        if (controls) {
                            controls.minDistance = Math.max(150, Math.min(250, dist * 0.65));
                            controls.maxDistance = Math.max(450, dist * 1.65);
                        }

                        if (cam && typeof cam.setViewOffset === 'function') {
                            const midX = ((left + right) / 2) - mapRect.left;
                            const midY = ((top + bottom) / 2) - mapRect.top;
                            const offX = (w / 2) - midX;
                            const offY = (h / 2) - midY;
                            if (Math.abs(offX) > 2 || Math.abs(offY) > 2) {
                                cam.setViewOffset(w, h, Math.round(offX), Math.round(offY), w, h);
                            } else if (typeof cam.clearViewOffset === 'function') {
                                cam.clearViewOffset();
                            }
                        }

                        if (recalcAltitude && typeof map.pointOfView === 'function') {
                            const pov = map.pointOfView() || {};
                            map.pointOfView({ lat: pov.lat || 0, lng: pov.lng || 0, altitude }, 0);
                        }
                    }

                    fitGlobeViewport(true);
                    let globeResizeTimer = null;
                    const scheduleGlobeFit = () => {
                        if (globeResizeTimer) clearTimeout(globeResizeTimer);
                        globeResizeTimer = setTimeout(() => fitGlobeViewport(true), 60);
                    };
                    window.addEventListener('resize', scheduleGlobeFit);
                    if (typeof ResizeObserver !== 'undefined' && mapNode) {
                        new ResizeObserver(scheduleGlobeFit).observe(mapNode);
                    }




                    let fetchInFlight = false;
                    let refreshTimer = null;
                    let isPaneVisible = true;
                    const ensureCountries = () => {
                        if (cachedCountries) return Promise.resolve(cachedCountries);
                        if (!countriesFetchPromise) {
                            countriesFetchPromise = (async () => {
                                try {
                                    if (!LM_COUNTRIES_GZ_B64 || typeof DecompressionStream !== 'function') {
                                        cachedCountries = { type: 'FeatureCollection', features: [] };
                                        return cachedCountries;
                                    }
                                    const bin = Uint8Array.from(atob(LM_COUNTRIES_GZ_B64), c => c.charCodeAt(0));
                                    const ds = new Blob([bin]).stream().pipeThrough(new DecompressionStream('gzip'));
                                    const coordsList = await new Response(ds).json();
                                    cachedCountries = {
                                        type: 'FeatureCollection',
                                        features: Array.isArray(coordsList) ? coordsList.map(coords => ({
                                            type: 'Feature',
                                            geometry: { type: 'MultiPolygon', coordinates: coords }
                                        })) : []
                                    };
                                    if (!LM_EARTH_IMG) {
                                        proceduralEarthImg = createProceduralEarthTexture(cachedCountries, cachedPlaces);
                                        if (loadSettings().ground) map.globeImageUrl(proceduralEarthImg);
                                    }
                                    return cachedCountries;
                                } catch (_) {
                                    return null;
                                }
                            })();
                        }
                        return countriesFetchPromise;
                    };
                    const ensurePlaces = () => {
                        if (cachedPlaces) return Promise.resolve(cachedPlaces);
                        if (!placesFetchPromise) {
                            placesFetchPromise = (async () => {
                                try {
                                    if (!LM_PLACES_B64) {
                                        cachedPlaces = { type: 'FeatureCollection', features: [] };
                                        return cachedPlaces;
                                    }
                                    const bin = Uint8Array.from(atob(LM_PLACES_B64), c => c.charCodeAt(0));
                                    const rows = JSON.parse(new TextDecoder().decode(bin));
                                    cachedPlaces = {
                                        type: 'FeatureCollection',
                                        features: Array.isArray(rows) ? rows.map(r => ({
                                            type: 'Feature',
                                            properties: { name: r[0] || '', latitude: Number(r[1]), longitude: Number(r[2]) }
                                        })) : []
                                    };
                                    if (!LM_EARTH_IMG) {
                                        proceduralEarthImg = createProceduralEarthTexture(cachedCountries, cachedPlaces);
                                        if (loadSettings().ground) map.globeImageUrl(proceduralEarthImg);
                                    }
                                    return cachedPlaces;
                                } catch (_) {
                                    return null;
                                }
                            })();
                        }
                        return placesFetchPromise;
                    };
                    const paneEl = mapNode ? mapNode.closest('#pane-livemap') : null;
                    if (paneEl && !paneEl.classList.contains('active')) {
                        isPaneVisible = false;
                    }

                    function updateAnimPauseState(s) {
                        const activeCfg = s || loadSettings();
                        const shouldPause = (activeCfg.pauseBackground !== false) && (document.hidden || !isPaneVisible);
                        if (shouldPause) {
                            if (typeof map.pauseAnimation === 'function') map.pauseAnimation();
                            pauseAnimation();
                        } else {
                            if (typeof map.resumeAnimation === 'function') map.resumeAnimation();
                            resumeAnimation();
                        }
                    }

                    applyRuntimeSettings = function (cfg) {
                        const s = sanitizeSettings(cfg || loadSettings());

                        // 1. Resolution / GPU fill-rate scaling
                        const renderer = typeof map.renderer === 'function' ? map.renderer() : null;
                        if (renderer && typeof renderer.setPixelRatio === 'function') {
                            const maxPr = s.performanceMode === 'high' ? 2 : (s.performanceMode === 'low' ? 0.75 : 1.25);
                            const pr = Math.max(0.25, Math.min(maxPr, Number(s.resolution) || 1));
                            renderer.setPixelRatio(Math.min(window.devicePixelRatio || 1, pr));
                        }

                        // 2. Ground texture, bump map, sky background & atmosphere
                        if (s.ground && !s.powerSaving && s.performanceMode !== 'low') {
                            map.globeImageUrl(getEarthImg());
                            map.bumpImageUrl(null);
                            map.backgroundImageUrl(s.performanceMode === 'low' ? null : getSkyImg());
                            if (!LM_EARTH_IMG) { ensureCountries(); ensurePlaces(); }
                            if (typeof map.showAtmosphere === 'function') map.showAtmosphere(true);
                        } else {
                            map.globeImageUrl(s.ground ? getEarthImg() : null);
                            map.bumpImageUrl(null);
                            map.backgroundImageUrl(null);
                            if (!LM_EARTH_IMG && s.ground) { ensureCountries(); ensurePlaces(); }
                            if (typeof map.showAtmosphere === 'function') map.showAtmosphere(false);
                        }

                        // 3. Arc smoothness vs CPU cost
                        map.arcDashAnimateTime(
                            (s.powerSaving || s.performanceMode === 'low' || !s.animationMode)
                                ? 0
                                : () => Math.random() * 3200 + 400
                        );

                        // 4. Country borders layer (GeoJSON polygons cached cleanly)
                        if (s.country) {
                            const renderCountries = (countries) => {
                                if (!countries) return;
                                map
                                    .polygonsData(countries.features || [])
                                    .polygonCapColor(() => s.ground ? 'rgba(25,29,27,0.45)' : '#141c2f')
                                    .polygonSideColor(() => '#010f23')
                                    .polygonStrokeColor(() => '#334155')
                                    .polygonAltitude(s.performanceMode === 'high' ? 0.02 : 0.008);
                            };
                            if (cachedCountries) renderCountries(cachedCountries);
                            else ensureCountries().then(countries => { if (countries && loadSettings().country) renderCountries(countries); });
                        } else {
                            map.polygonsData([]);
                        }

                        // 5. Landmark city labels layer (cached cleanly)
                        if (s.landmark) {
                            const renderLandmarks = (places) => {
                                if (!places) return;
                                map
                                    .labelsData(places.features || [])
                                    .labelLat(d => d.properties.latitude)
                                    .labelLng(d => d.properties.longitude)
                                    .labelText(d => d.properties.name)
                                    .labelSize(1)
                                    .labelColor(() => 'rgba(255, 165, 0, 0.75)')
                                    .labelResolution(s.performanceMode === 'high' ? 2 : 1)
                                    .labelAltitude(0.02);
                            };
                            if (cachedPlaces) renderLandmarks(cachedPlaces);
                            else ensurePlaces().then(places => { if (places && loadSettings().landmark) renderLandmarks(places); });
                        } else {
                            map.labelsData([]);
                        }

                        // 6. Cap existing arcs/markers if maxArcs lowered
                        if (typeof map.arcsData === 'function' && map.arcsData().length > s.maxArcs) {
                            map.arcsData(map.arcsData().slice(-s.maxArcs));
                        }
                        if (typeof map.htmlElementsData === 'function' && map.htmlElementsData().length > s.maxArcs * 2) {
                            map.htmlElementsData(map.htmlElementsData().slice(-(s.maxArcs * 2)));
                        }

                        // 7. Auto rotation & polling interval
                        updateAnimPauseState(s);
                        if (typeof scheduleAttackFetch === 'function') {
                            if (isLiveMapActive()) scheduleAttackFetch();
                            else if (refreshTimer) { clearTimeout(refreshTimer); refreshTimer = null; }
                        }
                    };

                    function isLiveMapActive() {
                        return Boolean(isPaneVisible) && !document.hidden;
                    }

                    function activateLiveMapPolling() {
                        if (!isLiveMapActive()) {
                            if (refreshTimer) { clearTimeout(refreshTimer); refreshTimer = null; }
                            return;
                        }
                        if (typeof fetchAttackData === 'function' && !fetchInFlight) {
                            fetchAttackData();
                        }
                    }

                    window.addEventListener('phrq:livemap-active', (e) => {
                        isPaneVisible = !(e && e.detail && e.detail.active === false);
                        updateAnimPauseState();
                        if (isPaneVisible) {
                            scheduleGlobeFit();
                            activateLiveMapPolling();
                        } else if (refreshTimer) {
                            clearTimeout(refreshTimer);
                            refreshTimer = null;
                        }
                    });
                    if (paneEl && typeof MutationObserver !== 'undefined') {
                        new MutationObserver(() => {
                            const nowActive = paneEl.classList.contains('active');
                            if (nowActive !== isPaneVisible) {
                                isPaneVisible = nowActive;
                                updateAnimPauseState();
                                if (isPaneVisible) {
                                    scheduleGlobeFit();
                                    activateLiveMapPolling();
                                } else if (refreshTimer) {
                                    clearTimeout(refreshTimer);
                                    refreshTimer = null;
                                }
                            }
                        }).observe(paneEl, { attributes: true, attributeFilter: ['class'] });
                    }
                    document.addEventListener('visibilitychange', () => {
                        updateAnimPauseState();
                        activateLiveMapPolling();
                    });
                    applyRuntimeSettings(loadSettings());

                    //map.renderer().setPixelRatio(window.devicePixelRatio / 1); // Reduce resolution


                    // Fetch attack data (strictly only when LiveMap pane is active and visible)
                    async function fetchAttackData() {
                        if (!isLiveMapActive()) {
                            if (refreshTimer) { clearTimeout(refreshTimer); refreshTimer = null; }
                            return;
                        }
                        if (fetchInFlight) return;
                        fetchInFlight = true;
                        try {
                            const lmReqUrl = new URL(window.location.href);
                            lmReqUrl.hash = '';
                            lmReqUrl.searchParams.set('action', 'livemap');
                            const response = await fetch(lmReqUrl.toString(), {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.content || ''
                                }
                            });
                            if (!response.ok) throw new Error(`HTTP \${response.status}`);
                            const data = await response.json();
                            processAttackData(Array.isArray(data) ? data : []);
                            setLiveStatus(`Live · \${Array.isArray(data) ? data.length : 0} requests`, 'ok');
                        } catch (error) {
                            setLiveStatus('Live map connection failed', 'error');
                        } finally {
                            fetchInFlight = false;
                            if (isLiveMapActive()) scheduleAttackFetch();
                        }
                    }

                    function scheduleAttackFetch() {
                        if (refreshTimer) { clearTimeout(refreshTimer); refreshTimer = null; }
                        if (!isLiveMapActive()) return;
                        const delay = Math.max(1000, Math.min(60000, Number(loadSettings().refreshment) || 10000));
                        refreshTimer = setTimeout(fetchAttackData, delay);
                    }



                    // Store processed attack data for comparison
                    const processedAttacks = new Map();

                    // Calculate center point between host and client markers
                    function getMidpoint(lat1, lng1, lat2, lng2) {
                        // console.log([lat1, lng1, lat2, lng2]);

                        // Convert degrees to radians
                        const toRadians = deg => deg * Math.PI / 180;
                        const toDegrees = rad => rad * 180 / Math.PI;

                        // Latitude and longitude in radians
                        const lat1Rad = toRadians(lat1);
                        const lat2Rad = toRadians(lat2);
                        const lng1Rad = toRadians(lng1);
                        const lng2Rad = toRadians(lng2);

                        // Calculate the midpoint latitude and longitude
                        const dLng = lng2Rad - lng1Rad;

                        // Calculate Bx and By using spherical trigonometry
                        const Bx = Math.cos(lat2Rad) * Math.cos(dLng);
                        const By = Math.cos(lat2Rad) * Math.sin(dLng);

                        // Calculate the midpoint latitude and longitude in radians
                        const midLatRad = Math.atan2(
                            Math.sin(lat1Rad) + Math.sin(lat2Rad),
                            Math.sqrt((Math.cos(lat1Rad) + Bx) * (Math.cos(lat1Rad) + Bx) + By * By)
                        );

                        const midLngRad = lng1Rad + Math.atan2(By, Math.cos(lat1Rad) + Bx);

                        // Convert back to degrees
                        const midLat = toDegrees(midLatRad);
                        let midLng = toDegrees(midLngRad);

                        // Normalize the longitude to be within -180° to 180°
                        if (midLng > 180) {
                            midLng -= 360;
                        } else if (midLng < -180) {
                            midLng += 360;
                        }

                        // console.log({ lat: midLat, lng: midLng });

                        // Return the calculated midpoint
                        return {
                            lat: midLat,
                            lng: midLng
                        };
                    }



                    // Process and display attack data
                    function processAttackData(data) {
                        const newAttacks = data.filter(attack => !processedAttacks.has(`\${attack.clientLat}-\${attack.clientLon}-\${attack.requestFLOAT}`));
                        
                        if (newAttacks.length > 0) {
                            newAttacks.forEach(attack => processedAttacks.set(`\${attack.clientLat}-\${attack.clientLon}-\${attack.requestFLOAT}`, attack)); // Add new attacks

                            // Separate client and host markers for NEW attacks only
                            const markersData = newAttacks.flatMap(item => [{
                                    lat: item.clientLat,
                                    lng: item.clientLon,
                                    color: clientColor,
                                    role: 'client',
                                    type: item.requestMETHOD
                                },
                                {
                                    lat: item.hostLat,
                                    lng: item.hostLon,
                                    color: hostColor,
                                    role: 'host',
                                    type: item.requestMETHOD
                                }
                            ]);

                            const arcsData = newAttacks.map(item => ({
                                startLat: item.clientLat,
                                startLng: item.clientLon,
                                endLat: item.hostLat, // server as the endpoint
                                endLng: item.hostLon,
                                color: getColor(item.requestMETHOD)
                            }));




                            const liveSettings = loadSettings();
                            const cap = liveSettings.maxArcs || 40;
                            map.htmlElementsData(map.htmlElementsData().concat(markersData).slice(-(cap * 2))).htmlElement(marker => {
                                const el = document.createElement('div');
                                el.innerHTML = markerSvg;
                                el.style.color = marker.color;
                                el.style.width = '16px'; // Adjust marker size
                                el.className = 'marker';
                                el.title = `\${marker.role.toUpperCase()}`;
                                el.style['pointer-events'] = 'auto';
                                el.style.cursor = 'pointer';
                                el.onclick = () => {
                                    // document.getElementById('attack-info').textContent = `Clicked \${marker.role} marker at Lat: \${marker.lat}, Lng: \${marker.lng}`;
                                };

                                // Tooltip functionality
                                el.onmouseover = () => {
                                    showTooltip(marker.lat, marker.lng, el);
                                };
                                el.onmouseout = () => {
                                    hideTooltip();
                                };
                                return el;
                            });


                            map.arcsData(map.arcsData().concat(arcsData).slice(-cap)); // Add new arcs

                            addToAttackList(newAttacks); // Add only new attacks to the list


                            if (liveSettings.focusMode) {
                                // Calculate center point between the first client attack and server (host)
                                const {
                                    lat: centerLat,
                                    lng: centerLng
                                } = getMidpoint(
                                    newAttacks[0].clientLat,
                                    newAttacks[0].clientLon,
                                    newAttacks[0].hostLat,
                                    newAttacks[0].hostLon
                                );

                                // Immediately center and auto-rotate the map on the new attack point
                                map.pointOfView({
                                    lat: centerLat,
                                    lng: centerLng
                                }, 1000);
                            }

                            pauseAnimation(); // Disable rotation for cleanup

                            const detailsContent = document.getElementById("details-content");
                            const makeUnselectButton = document.getElementById("makeUnselect");
                            const contentLength = detailsContent.textContent.length;

                            if ((contentLength < 50) || (contentLength >= 50 && (!makeUnselectButton || !makeUnselectButton.hasAttribute("data")))) {
                                let details = newAttacks[0];
                                let formattedHTML = "";

                                for (const [key, value] of Object.entries(details)) {
                                    formattedHTML += `<strong>\${escapeHtml(key)}</strong>: \${escapeHtml(value)}<br>`;
                                }
                                formattedHTML += '<button id="makeUnselect" data="auto" onclick="makeUnselect()">Clear Details</button>';

                                detailsContent.innerHTML = formattedHTML;
                            }

                            // console.log(loadSettings());
                            

                            // Remove client markers and arcs after 5 seconds
                            setTimeout(() => {
                                pauseAnimation(); // Disable rotation for cleanup

                                const markersToRemove = newAttacks.map(attack => `\${attack.clientLat}-\${attack.clientLon}`);

                                // Remove markers for host and client
                                const updatedMarkers = map.htmlElementsData().filter(marker =>
                                    marker.role === 'host' || !markersToRemove.includes(`\${marker.lat}-\${marker.lng}`)
                                );
                                map.htmlElementsData(updatedMarkers);

                                // Remove arcs associated with the new attacks
                                const updatedArcs = map.arcsData().filter(arc =>
                                    !newAttacks.some(attack =>
                                        arc.startLat === attack.clientLat && arc.startLng === attack.clientLon
                                    )
                                );

                                map.arcsData(updatedArcs);

                                // Enable auto-rotation again after cleanup
                                resumeAnimation(); // Enable auto-rotation

                                if ((contentLength < 50) || (contentLength >= 50 && makeUnselectButton && makeUnselectButton.hasAttribute("data"))) {
                                    document.getElementById("details-content").innerHTML = "Select a request to view details.";
                                }

                                if (loadSettings().focusMode) {
                                    map.pointOfView({ lat: 0, lng: 0 }, 1000);
                                }
                            }, loadSettings()['viewTime']);
                        } else {
                            // If no new attacks, just update the attack list
                            addToAttackList([]);
                            resumeAnimation(); // Enable auto-rotation
                        }
                    }

                        function escapeHtml(value) {
                            const node = document.createElement('div');
                            node.textContent = value == null ? '' : String(value);
                            return node.innerHTML;
                        }

                        function truncateString(str, maxLength) {
                            if (str && str.length > maxLength) {
                                return str.substring(0, maxLength) + "...";
                            }
                            return str;
                        }


                    function addToAttackList(data) {
                        const attackList = document.getElementById('attack-list');
                        const maxItems = 100; // Define the maximum number of items allowed in the list

                        // Create a Map to keep track of unique entries by their unique keys
                        const existingEntries = new Map();

                        // Loop through the current items in the attack list to populate the Map
                        attackList.querySelectorAll('li.attack-card').forEach(item => {
                            const requestTime = item.querySelector('.attack-time').textContent.trim();
                            const requestMethod = item.querySelector('.attack-type').textContent.trim(); // Mapped from requestMETHOD
                            const privateIp = item.querySelector('.attack-body .attack-ip').textContent.trim();
                            const publicIp = item.querySelector('.attack-body .attack-ip:nth-child(3)').textContent.trim(); // Adjust if not correct
                            const netkey = item.dataset.netkey; // Assuming this is stored as a data attribute
                            const devicekey = item.dataset.devicekey; // Assuming this is stored as a data attribute

                            const entryKey = `\${requestTime}-\${requestMethod}-\${privateIp}-\${publicIp}-\${netkey}-\${devicekey}`;
                            existingEntries.set(entryKey, item);
                        });

                        // Add or update entries based on the new data received
                        data.forEach(item => {
                            const requestTime = new Date(item.requestTime * 1000).toLocaleTimeString();
                            const requestFLOAT = item.requestFLOAT ? parseFloat(item.requestFLOAT).toFixed(2) : '';
                            
                            const entryKey = `\${requestTime}-\${requestFLOAT}-\${item.requestMETHOD}-\${item.hostIP}-\${item.clientIP}-\${item.netkey}-\${item.devicekey}`;

                            if (existingEntries.has(entryKey)) {
                                const existingItem = existingEntries.get(entryKey);
                                attackList.prepend(existingItem); // Move the existing item to the top
                            } else {
                                let connection = '»';

                                function isValidIP(ip) {
                                    const ipRegex = /^(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)\.(25[0-5]|2[0-4][0-9]|[01]?[0-9][0-9]?)$/;
                                    return ipRegex.test(ip);
                                }

                                function ipInRange(ip1, ip2) {
                                    // Check if either ip1 or ip2 is null or not a string
                                    if (typeof ip1 !== 'string' || !ip1 || typeof ip2 !== 'string' || !ip2) {
                                        return false; // Or handle as needed, e.g., return false or throw an error
                                    }
                                    // Extract the first three octets to check for matching ranges (Class C network)
                                    const range1 = ip1.split('.').slice(0, 3).join('.');
                                    const range2 = ip2.split('.').slice(0, 3).join('.');
                                    return range1 === range2;
                                }

                                // Check conditions and update connection value
                                if (ipInRange(item.clientIP, item.hostIP) && item.clientIP === item.hostIP) {
                                    connection = '« local »';
                                } else if (!ipInRange(item.clientIP, item.hostIP) && item.clientIP != item.hostIP && item.clientVpn === false) {
                                    connection = '« remote »';
                                } else if (ipInRange(item.clientIP, item.hostIP) && item.clientIP === item.hostIP && item.clientVpn === true && item.hostVpn === true) {
                                    connection = '« local|vpn »';
                                } else if (item.clientIP !== item.hostIP && item.clientVpn === true) {
                                    connection = '« vpn »';
                                } else {
                                    connection = '»';
                                }
                                
                                const li = document.createElement('li');
                                li.className = 'attack-card';
                                li.dataset.netkey = item.netkey;
                                li.dataset.devicekey = item.devicekey;
                                li.dataset.requesttime = item.requestTime; // Store requestTIME as a data attribute
                                li.dataset.requestFLOAT = item.requestFLOAT; // Store requestFLOAT as a data attribute
                                li.dataset.data = encodeObjectToBase64(item); // Store requestFLOAT as a data attribute
                                const ccRaw = (typeof item.clientCountryCode === 'string') ? item.clientCountryCode.trim() : '';
                                const ccValid = /^[a-z]{2}$/i.test(ccRaw) ? ccRaw.toLowerCase() : '';
                                const safeCountry = escapeHtml(item.clientCountry || '');
                                const safeMethod = escapeHtml(item.requestMETHOD || '');
                                const safeMethodColor = escapeHtml(getColor(item.requestMETHOD));
                                const safeClientIp = escapeHtml(item.clientIP || '');
                                const safeHostIp = escapeHtml(item.hostIP || '');
                                const safeUrl = escapeHtml(item.requestURL || '');
                                const safePlatform = escapeHtml(item.clientPlatform || '');
                                const safeDevKey = escapeHtml(truncateString(item.devicekey || '', 10));
                                const safeBrowser = escapeHtml(item.clientBrowser || '');
                                const safeTime = escapeHtml(requestTime);
                                const safeConn = escapeHtml(connection);
                                li.innerHTML = `
                                    <div class="attack-header">
                                        <div class="attack-country" tooltipData="\${safeCountry}">
                                            \${ccValid ? `<img src="https://flagcdn.com/w320/\${ccValid}.png" alt="\${safeCountry}">\${escapeHtml(ccRaw)}` : escapeHtml(ccRaw)}
                                        </div>
                                        <div class="attack-time">\${safeTime}</div>
                                        <div class="attack-type" style="background-color:\${safeMethodColor};">\${safeMethod}</div>
                                    </div>
                                    <div class="attack-body">
                                        <div class="attack-ip">\${safeClientIp}</div>
                                        <div class="attack-time">\${safeConn}</div>
                                        <div class="attack-ip">\${safeHostIp}</div>
                                    </div>
                                    <div class="attack-body">
                                        <div class="attack-time">\${safeMethod} »</div>
                                        <div class="attack-time">\${safeUrl}</div>
                                    </div>
                                    <div class="attack-footer">
                                        <div class="attack-device">\${safePlatform}</div>
                                        <div class="attack-time">« \${safeDevKey} »</div>
                                        <div class="attack-network">\${safeBrowser}</div>
                                    </div>
                                `;

                                attackList.prepend(li);
                                existingEntries.set(entryKey, li);
                            }
                        });

                        // Manage list length by removing excess items
                        while (attackList.children.length > maxItems) {
                            attackList.removeChild(attackList.lastChild);
                        }

                        // Optional: Realign or sort the list based on the time and requestFLOAT if necessary
                        realignAttackList(attackList);
                    }


                    // Function to realign the attack list based on requestTIME, requestFLOAT, and datetime
                    function realignAttackList(attackList) {
                        const itemsArray = Array.from(attackList.children);

                        // Sort items by requestTIME and requestFLOAT (if available)
                        itemsArray.sort((a, b) => {
                            const timeA = parseInt(a.dataset.requesttime || a.querySelector('.attack-time').textContent.trim(), 10);
                            const timeB = parseInt(b.dataset.requesttime || b.querySelector('.attack-time').textContent.trim(), 10);
                            
                            const floatA = parseFloat(a.dataset.requestfloat || 0);
                            const floatB = parseFloat(b.dataset.requestfloat || 0);

                            // Sort by requestTIME (descending), then by requestFLOAT (descending)
                            return (timeB - timeA) || (floatB - floatA);
                        });

                        // Re-append items in the sorted order
                        itemsArray.forEach(item => attackList.appendChild(item));
                    }


                    // Function to add click event listener to attack-list items
                    function setAttackDetailsOnClick(listId, detailsId) {
                        const attackList = document.getElementById(listId);
                        const detailsContent = document.getElementById(detailsId);

                        // Delegate click event to the attack-list
                        attackList.addEventListener('click', (event) => {
                            const target = event.target.closest('li.attack-card'); // Select the closest attack-card li
                            if (target) {
                                const attackCountry = target.querySelector('.attack-country').textContent.trim();
                                const attackTime = target.querySelector('.attack-time').textContent.trim();
                                const attackType = target.querySelector('.attack-type').textContent.trim();
                                const attackIpFrom = target.querySelector('.attack-body .attack-ip').textContent.trim();
                                const attackIpTo = target.querySelector('.attack-body .attack-ip:nth-child(3)').textContent.trim();
                                const attackDevice = target.querySelector('.attack-device').textContent.trim();
                                const attackNetwork = target.querySelector('.attack-network').textContent.trim();

                                const decoded = decodeBase64ToObject(target.getAttribute('data-data'));

                                // Construct the details content
                                const detailsContent = document.getElementById("details-content");
                                let formattedHTML = "";
                                for (const [key, value] of Object.entries(decoded)) {
                                    formattedHTML += `<strong>\${escapeHtml(key)}</strong>: \${escapeHtml(value)}<br>`;
                                }
                                formattedHTML += '<button id="makeUnselect" onclick="makeUnselect()">Clear Details</button>';
                                detailsContent.innerHTML = formattedHTML;
                            
                            }
                        });
                    }



                    // Clear any content inside #details-content and set default text
                    function makeUnselect() {
                        document.getElementById("details-content").innerHTML = "Select a request to view details.";
                    }

                    // Tooltip functions
                    function showTooltip(latOrText, lngOrEl, maybeEl) {
                        const tooltip = document.getElementById('tooltip');
                        const el = maybeEl !== undefined ? maybeEl : lngOrEl;
                        if (!tooltip || !el) return;
                        tooltip.textContent = maybeEl !== undefined
                            ? `Lat: \${latOrText}, Lng: \${lngOrEl}`
                            : String(latOrText || '');
                        tooltip.style.display = 'block';
                        tooltip.style.top = `\${el.getBoundingClientRect().top}px`;
                        tooltip.style.left = `\${el.getBoundingClientRect().left + el.clientWidth}px`;
                    }

                    function hideTooltip() {
                        const tooltip = document.getElementById('tooltip');
                        tooltip.style.display = 'none';
                    }

                    // Define pause and resume animation functions
                    function pauseAnimation() {
                        map.controls().autoRotate = false; // Disable auto-rotate if enabled
                        map.controls().autoRotateSpeed = 0; // Set your desired rotation speed
                    }

                    function resumeAnimation() {
                        const s = loadSettings();
                        const shouldPause = (s.pauseBackground !== false) && (document.hidden || !isPaneVisible);
                        if (shouldPause) {
                            pauseAnimation();
                            return;
                        }
                        map.controls().autoRotate = Boolean(s.animationMode);
                        map.controls().autoRotateSpeed = s.animationMode ? Number(s.animationSpeed || 0) : 0;
                    }

                    // Function to initialize tooltips for elements with tooltipData attribute
                    function initializeTooltips() {
                        // Select all elements with tooltipData attribute
                        const tooltipElements = document.querySelectorAll('[tooltipData]');

                        tooltipElements.forEach(el => {
                            el.addEventListener('mouseover', () => {
                                const tooltipData = el.getAttribute('tooltipData'); // Get the tooltip data
                                showTooltip(tooltipData, el); // Show the tooltip with the data
                            });

                            el.addEventListener('mouseout', hideTooltip); // Hide the tooltip on mouse out
                        });
                    }



                    // Function to handle visibility change and window events
                    let eventListenersSet = false;
                    function handleAutoRotation() {
                        if (eventListenersSet) return; // Skip if listeners are already set

                        // Set event listeners for various events
                        document.addEventListener("visibilitychange", () => {
                            updateAnimPauseState();
                        });

                        window.addEventListener("beforeunload", () => {
                            pauseAnimation();
                        });

                        window.addEventListener("pagehide", () => {
                            pauseAnimation();
                        });

                        window.addEventListener("blur", () => {
                            pauseAnimation();
                        });

                        window.addEventListener("focus", () => {
                            resumeAnimation();
                        });
                        eventListenersSet = true;
                    }


                    // Initialize the fetch process and set the attack details click event
                    fetchAttackData();
                    handleAutoRotation();
                    setAttackDetailsOnClick('attack-list', 'details-content');
                    // Call this function after your DOM content is loaded
                    document.addEventListener('DOMContentLoaded', initializeTooltips);
                    }
                </script>
            </body>
            EOT;
        $livemapHtml = ob_get_clean();
        $csrfToken = class_exists('PHRO') && is_callable(['PHRO', 'getToken'])
            ? json_encode(PHRO::getToken(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
            : 'null';
        $csrfMeta = '<meta name="csrf-token" content="' . htmlspecialchars((string) json_decode($csrfToken), ENT_QUOTES, 'UTF-8') . '">';
        $livemapHtml = str_replace('<head>', '<head>' . $csrfMeta, $livemapHtml);
        if ($type === "ui") {
            return $livemapHtml;
        } else {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, max-age=0');
            header('X-Content-Type-Options: nosniff');

            $data = PHLS::get('livemap');

            return json_encode(is_array($data) ? array_values($data) : [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        
    }


    /**
     * Stream data to the client.
     *
     * @param int $sleep The number of seconds to sleep between data updates (min: 1, max: 300).
     * @param string $type The content type for the response (default: "text").
     * @param callable $callback The callback function to execute for generating data.
     */
    public static function stream(int $sleep = 1, string $type = "text", ?callable $callback = null)
    {
        if ($sleep < 1 || $sleep > 300) {
            throw new InvalidArgumentException("Sleep duration must be between 1 and 300 seconds.");
        }
        if ($callback === null) {
            throw new InvalidArgumentException("Stream callback cannot be null.");
        }

        header('Content-Type: ' . $type . '/event-stream');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');

        ob_implicit_flush(true);
        if (ob_get_level() > 0) {
            @ob_end_flush();
        }

        while (true) {
            if (connection_aborted()) {
                exit("Client disconnected, terminating stream.\n");
            }

            $data = call_user_func($callback);

            echo "data: " . json_encode($data) . "\n\n";

            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();

            sleep($sleep);
        }
    }

    private static function embeddedCountriesGzB64(): string {
        return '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';
    }

    private static function embeddedPlacesB64(): string {
        return 'W1siVmF0aWNhbiBDaXR5Iiw0MS45LDEyLjQ1XSxbIlNhbiBNYXJpbm8iLDQzLjkyLDEyLjQ3XSxbIlZhZHV6Iiw0Ny4xMyw5LjUyXSxbIkxvYmFtYmEiLC0yNi40NywzMS4yXSxbIkx1eGVtYm91cmciLDQ5LjYxLDYuMTNdLFsiUGFsaWtpciIsNi45MiwxNTguMTVdLFsiTWFqdXJvIiw3LjEsMTcxLjM4XSxbIkZ1bmFmdXRpIiwtOC41MiwxNzkuMjJdLFsiTWVsZWtlb2siLDcuNDksMTM0LjYzXSxbIkJpciBMZWhsb3UiLDI2LjEyLC05LjY1XSxbIk1vbmFjbyIsNDMuNzQsNy40MV0sWyJUYXJhd2EiLDEuMzQsMTczLjAyXSxbIk1vcm9uaSIsLTExLjcsNDMuMjRdLFsiQW5kb3JyYSIsNDIuNSwxLjUyXSxbIlBvcnQtb2YtU3BhaW4iLDEwLjY1LC02MS41Ml0sWyJLaWdhbGkiLC0xLjk1LDMwLjA2XSxbIk1iYWJhbmUiLC0yNi4zMiwzMS4xM10sWyJKdWJhIiw0LjgzLDMxLjU4XSxbIlRoZSBIYWd1ZSIsNTIuMDgsNC4yN10sWyJManVibGphbmEiLDQ2LjA2LDE0LjUxXSxbIkJyYXRpc2xhdmEiLDQ4LjE1LDE3LjEyXSxbIkRvaGEiLDI1LjI5LDUxLjUzXSxbIlBvZGdvcmljYSIsNDIuNDcsMTkuMjddLFsiU3JpIEphd2V3YXJkZW5lcHVyYSBLb3R0ZSIsNi45LDc5Ljk1XSxbIkJhZ3VpbyBDaXR5IiwxNi40MywxMjAuNTddLFsiRG9kb21hIiwtNi4xOCwzNS43NV0sWyJCZXJuIiw0Ni45Miw3LjQ3XSxbIkxhYXlvdW5lIiwyNy4xNSwtMTMuMl0sWyJQcmlzdGluYSIsNDIuNjcsMjEuMTddLFsiUm9zZWF1IiwxNS4zLC02MS4zOV0sWyJEamlib3V0aSIsMTEuNiw0My4xNV0sWyJQdXRyYWpheWEiLDIuOTEsMTAxLjddLFsiS3lvdG8iLDM1LjAzLDEzNS43NV0sWyJCYW5qdWwiLDEzLjQ1LC0xNi41OV0sWyJTa29wamUiLDQyLDIxLjQzXSxbIkJyaWRnZXRvd24iLDEzLjEsLTU5LjYyXSxbIlBvcnRvLU5vdm8iLDYuNDgsMi42Ml0sWyJCdWp1bWJ1cmEiLC0zLjM4LDI5LjM2XSxbIktpbmdzdG93biIsMTMuMTUsLTYxLjIxXSxbIkNhc3RyaWVzIiwxNCwtNjFdLFsiQmFzc2V0ZXJyZSIsMTcuMywtNjIuNzJdLFsiUG9ydCBMb3VpcyIsLTIwLjE3LDU3LjVdLFsiU2FpbnQgR2VvcmdlJ3MiLDEyLjA1LC02MS43NF0sWyJNYW5hbWEiLDI2LjI0LDUwLjU4XSxbIlNhaW50IEpvaG4ncyIsMTcuMTIsLTYxLjg1XSxbIk1vbnRldmlkZW8iLC0zNC44NiwtNTYuMTddLFsiTG9tw6kiLDYuMTMsMS4yMl0sWyJUdW5pcyIsMzYuOCwxMC4xOF0sWyJBYnUgRGhhYmkiLDI0LjQ3LDU0LjM3XSxbIkFzaGdhYmF0IiwzNy45NSw1OC4zOF0sWyJMdXNha2EiLC0xNS40MiwyOC4yOF0sWyJIYXJhcmUiLC0xNy44MiwzMS4wNF0sWyJEaWxpIiwtOC41NiwxMjUuNThdLFsiUG9ydCBWaWxhIiwtMTcuNzMsMTY4LjMyXSxbIlRlZ3VjaWdhbHBhIiwxNC4xLC04Ny4yMl0sWyJHZW9yZ2V0b3duIiw2LjgsLTU4LjE3XSxbIlJleWtqYXbDrWsiLDY0LjE1LC0yMS45NV0sWyJQb3J0LWF1LVByaW5jZSIsMTguNTQsLTcyLjM0XSxbIkthbXBhbGEiLDAuMzIsMzIuNThdLFsiUGFyYW1hcmlibyIsNS44NCwtNTUuMTddLFsiTmlhbWV5IiwxMy41MiwyLjEyXSxbIkR1c2hhbmJlIiwzOC41Niw2OC43N10sWyJBc3VuY2nDs24iLC0yNS4zLC01Ny42NF0sWyJNYW5hZ3VhIiwxMi4xNSwtODYuMjddLFsiRnJlZXRvd24iLDguNDcsLTEzLjIzXSxbIklzbGFtYWJhZCIsMzMuNyw3My4xN10sWyJLYXRobWFuZHUiLDI3LjcyLDg1LjMyXSxbIkJsb2VtZm9udGVpbiIsLTI5LjEyLDI2LjIzXSxbIlByZXRvcmlhIiwtMjUuNzEsMjguMjNdLFsiUG9ydCBNb3Jlc2J5IiwtOS40NiwxNDcuMTldLFsiSG9uaWFyYSIsLTkuNDQsMTU5Ljk1XSxbIlBhbmFtYSBDaXR5Iiw4Ljk3LC03OS41M10sWyJSYWJhdCIsMzQuMDMsLTYuODRdLFsiQ2hpyJlpbsSDdSIsNDcuMDEsMjguODZdLFsiTWFwdXRvIiwtMjUuOTYsMzIuNTldLFsiTW9nYWRpc2h1IiwyLjA3LDQ1LjM3XSxbIk11c2NhdCIsMjMuNjEsNTguNTldLFsiQ29sb21ibyIsNi45Myw3OS44Nl0sWyJVbGFhbmJhYXRhciIsNDcuOTIsMTA2LjkyXSxbIldpbmRob2VrIiwtMjIuNTcsMTcuMDhdLFsiQWJ1amEiLDkuMDgsNy41M10sWyJCaXNzYXUiLDExLjg3LC0xNS42XSxbIkFtbWFuIiwzMS45NSwzNS45M10sWyJWaWxuaXVzIiw1NC42OCwyNS4zMl0sWyJSaWdhIiw1Ni45NSwyNC4xXSxbIkJpc2hrZWsiLDQyLjg3LDc0LjU5XSxbIk1hc2VydSIsLTI5LjMyLDI3LjQ4XSxbIkFudGFuYW5hcml2byIsLTE4LjkyLDQ3LjUyXSxbIlF1aXRvIiwtMC4yMSwtNzguNV0sWyJTYW4gSm9zw6kiLDkuOTQsLTg0LjA4XSxbIlNhbiBTYWx2YWRvciIsMTMuNzEsLTg5LjJdLFsiS2luZ3N0b24iLDE3Ljk4LC03Ni43N10sWyJOZGphbWVuYSIsMTIuMTEsMTUuMDVdLFsiTWFsYWJvIiwzLjc1LDguNzhdLFsiQXNtYXJhIiwxNS4zMywzOC45M10sWyJaYWdyZWIiLDQ1LjgsMTZdLFsiVGFsbGlubiIsNTkuNDMsMjQuNzNdLFsiTGlsb25nd2UiLC0xMy45OCwzMy43OF0sWyJHdWF0ZW1hbGEiLDE0LjYyLC05MC41M10sWyJMaWJyZXZpbGxlIiwwLjM5LDkuNDZdLFsiU3V2YSIsLTE4LjEzLDE3OC40NF0sWyJWYWxwYXJhw61zbyIsLTMzLjA1LC03MS42Ml0sWyJOb3Vha2Nob3R0IiwxOC4wOSwtMTUuOThdLFsiQmFtYWtvIiwxMi42NSwtOF0sWyJCZWlydXQiLDMzLjg3LDM1LjUxXSxbIlRiaWxpc2kiLDQxLjczLDQ0Ljc5XSxbIkFzdGFuYSIsNTEuMTgsNzEuNDNdLFsiVmllbnRpYW5lIiwxNy45NywxMDIuNl0sWyJCcmF6emF2aWxsZSIsLTQuMjYsMTUuMjhdLFsiQ29uYWtyeSIsOS41MywtMTMuNjhdLFsiWWFtb3Vzc291a3JvIiw2LjgyLC01LjI4XSxbIk90dGF3YSIsNDUuNDIsLTc1LjddLFsiQmVsZ3JhZGUiLDQ0LjgyLDIwLjQ3XSxbIkJhbmRhciBTZXJpIEJlZ2F3YW4iLDQuODgsMTE0LjkzXSxbIlN1Y3JlIiwtMTkuMDQsLTY1LjI2XSxbIkJlbG1vcGFuIiwxNy4yNSwtODguNzddLFsiQmFuZ3VpIiw0LjM3LDE4LjU2XSxbIllhb3VuZGUiLDMuODcsMTEuNTJdLFsiVGlyYW5hIiw0MS4zMywxOS44Ml0sWyJZZXJldmFuIiw0MC4xOCw0NC41MV0sWyJCYWt1Iiw0MC40LDQ5Ljg2XSxbIlBobm9tIFBlbmgiLDExLjU1LDEwNC45Ml0sWyJMYSBQYXoiLC0xNi41LC02OC4xNV0sWyJDb3Rvbm91Iiw2LjQsMi41Ml0sWyJTb2ZpYSIsNDIuNjgsMjMuMzJdLFsiTWluc2siLDUzLjksMjcuNTddLFsiVGhpbXBodSIsMjcuNDcsODkuNjRdLFsiR2Fib3JvbmUiLC0yNC42NSwyNS45MV0sWyJDYW5iZXJyYSIsLTM1LjI4LDE0OS4xM10sWyJPdWFnYWRvdWdvdSIsMTIuMzcsLTEuNTJdLFsiU2FyYWpldm8iLDQzLjg1LDE4LjM4XSxbIk5heXB5aWRhdyIsMTkuNzcsOTYuMTJdLFsiTnVrdWFsb2ZhIiwtMjEuMTQsLTE3NS4yMl0sWyJIYXJnZXlzYSIsOS41Niw0NC4wN10sWyJWaWN0b3JpYSIsLTQuNjIsNTUuNDVdLFsiU8OjbyBUb23DqSIsMC4zMyw2LjczXSxbIkFwaWEiLC0xMy44NCwtMTcxLjc0XSxbIlZhbGxldHRhIiwzNS45LDE0LjUxXSxbIk1hbMOpIiw0LjE3LDczLjVdLFsiSmVydXNhbGVtIiwzMS43OCwzNS4yMV0sWyJQcmFpYSIsMTQuOTIsLTIzLjUyXSxbIk5hc3NhdSIsMjUuMDgsLTc3LjM1XSxbIk5pY29zaWEiLDM1LjE3LDMzLjM3XSxbIldlbGxpbmd0b24iLC00MS4zLDE3NC43OF0sWyJIYW5vaSIsMjEuMDMsMTA1Ljg1XSxbIkFua2FyYSIsMzkuOTMsMzIuODZdLFsiQnVkYXBlc3QiLDQ3LjUsMTkuMDhdLFsiU2FuYWEiLDE1LjM1LDQ0LjIxXSxbIkJ1Y2hhcmVzdCIsNDQuNDMsMjYuMV0sWyJEYW1hc2N1cyIsMzMuNSwzNi4zXSxbIkxpc2JvbiIsMzguNzIsLTkuMTRdLFsiS2hhcnRvdW0iLDE1LjU5LDMyLjUzXSxbIk9zbG8iLDU5LjkyLDEwLjc1XSxbIldhcnNhdyIsNTIuMjUsMjFdLFsiUHlvbmd5YW5nIiwzOS4wMiwxMjUuNzVdLFsiRGFyIGVzIFNhbGFhbSIsLTYuOCwzOS4yN10sWyJEdWJsaW4iLDUzLjMzLC02LjI1XSxbIk1vbnJvdmlhIiw2LjMxLC0xMC44XSxbIkt1YWxhIEx1bXB1ciIsMy4xNywxMDEuN10sWyJIYXZhbmEiLDIzLjEzLC04Mi4zNl0sWyJQcmFndWUiLDUwLjA4LDE0LjQ3XSxbIkt1d2FpdCIsMjkuMzcsNDcuOThdLFsiU2FudG8gRG9taW5nbyIsMTguNDcsLTY5LjldLFsiQWNjcmEiLDUuNTUsLTAuMjJdLFsiVHJpcG9saSIsMzIuODksMTMuMThdLFsiVGVsIEF2aXYtWWFmbyIsMzIuMDgsMzQuNzddLFsiSGVsc2lua2kiLDYwLjE4LDI0LjkzXSxbIkvDuGJlbmhhdm4iLDU1LjY4LDEyLjU2XSxbIkFiaWRqYW4iLDUuMzIsLTQuMDRdLFsiQnJhc8OtbGlhIiwtMTUuNzgsLTQ3LjkyXSxbIkJydXNzZWxzIiw1MC44Myw0LjMzXSxbIkRoYWthIiwyMy43Miw5MC40MV0sWyJMdWFuZGEiLC04Ljg0LDEzLjIzXSxbIkFsZ2llcnMiLDM2Ljc2LDMuMDVdLFsiUmFuZ29vbiIsMTYuNzgsOTYuMTddLFsiU2FuIEZyYW5jaXNjbyIsMzcuNzQsLTEyMi40Nl0sWyJEZW52ZXIiLDM5Ljc0LC0xMDQuOThdLFsiSG91c3RvbiIsMjkuODIsLTk1LjM0XSxbIk1pYW1pIiwyNS43OSwtODAuMjJdLFsiQXRsYW50YSIsMzMuODMsLTg0LjRdLFsiQ2hpY2FnbyIsNDEuODMsLTg3Ljc1XSxbIkNhcmFjYXMiLDEwLjUsLTY2LjkyXSxbIktpZXYiLDUwLjQzLDMwLjUyXSxbIkR1YmFpIiwyNS4yMyw1NS4yOF0sWyJUYXNoa2VudCIsNDEuMzEsNjkuMjldLFsiTWFkcmlkIiw0MC40LC0zLjY4XSxbIkdlbmV2YSIsNDYuMjEsNi4xNF0sWyJTdG9ja2hvbG0iLDU5LjM1LDE4LjFdLFsiQmFuZ2tvayIsMTMuNzUsMTAwLjUyXSxbIkxpbWEiLC0xMi4wNSwtNzcuMDVdLFsiRGFrYXIiLDE0LjcyLC0xNy40N10sWyJKb2hhbm5lc2J1cmciLC0yNi4xNywyOC4wM10sWyJBbXN0ZXJkYW0iLDUyLjM1LDQuOTJdLFsiQ2FzYWJsYW5jYSIsMzMuNiwtNy42Ml0sWyJTZW91bCIsMzcuNTcsMTI3XSxbIk1hbmlsYSIsMTQuNiwxMjAuOThdLFsiTW9udGVycmV5IiwyNS42NywtMTAwLjMzXSxbIkJlcmxpbiIsNTIuNTIsMTMuNF0sWyLDnHLDvG1xaSIsNDMuODEsODcuNThdLFsiQ2hlbmdkdSIsMzAuNjcsMTA0LjA3XSxbIsWMc2FrYSIsMzQuNzUsMTM1LjQ2XSxbIktpbnNoYXNhIiwtNC4zMywxNS4zMV0sWyJOZXcgRGVsaGkiLDI4LjYsNzcuMl0sWyJCYW5nYWxvcmUiLDEyLjk3LDc3LjU2XSxbIkF0aGVucyIsMzcuOTgsMjMuNzNdLFsiQmFnaGRhZCIsMzMuMzQsNDQuMzldLFsiQWRkaXMgQWJhYmEiLDkuMDMsMzguN10sWyJUZWhyYW4iLDM1LjY3LDUxLjQyXSxbIlZhbmNvdXZlciIsNDkuMjcsLTEyMy4xMl0sWyJUb3JvbnRvIiw0My43LC03OS40Ml0sWyJCdWVub3MgQWlyZXMiLC0zNC42LC01OC40XSxbIkthYnVsIiwzNC41Miw2OS4xOF0sWyJWaWVubmEiLDQ4LjIsMTYuMzddLFsiTWVsYm91cm5lIiwtMzcuODIsMTQ0Ljk4XSxbIlRhaXBlaSIsMjUuMDQsMTIxLjU3XSxbIkF1Y2tsYW5kIiwtMzYuODUsMTc0Ljc2XSxbIkxvcyBBbmdlbGVzIiwzMy45OSwtMTE4LjE4XSxbIldhc2hpbmd0b24sIEQuQy4iLDM4LjksLTc3LjAxXSxbIk5ldyBZb3JrIiw0MC43NSwtNzMuOThdLFsiTG9uZG9uIiw1MS41LC0wLjEyXSxbIklzdGFuYnVsIiw0MS4xLDI5LjAxXSxbIlJpeWFkaCIsMjQuNjQsNDYuNzddLFsiQ2FwZSBUb3duIiwtMzMuOTIsMTguNDNdLFsiTW9zY293Iiw1NS43NSwzNy42Ml0sWyJNZXhpY28gQ2l0eSIsMTkuNDQsLTk5LjEzXSxbIkxhZ29zIiw2LjQ0LDMuMzldLFsiUm9tZSIsNDEuOSwxMi40OF0sWyJCZWlqaW5nIiwzOS45MywxMTYuMzldLFsiTmFpcm9iaSIsLTEuMjgsMzYuODJdLFsiSmFrYXJ0YSIsLTYuMTcsMTA2LjgzXSxbIkJvZ290YSIsNC42LC03NC4wOF0sWyJDYWlybyIsMzAuMDUsMzEuMjVdLFsiU2hhbmdoYWkiLDMxLjIyLDEyMS40NF0sWyJUb2t5byIsMzUuNjksMTM5Ljc1XSxbIk11bWJhaSIsMTkuMDIsNzIuODZdLFsiUGFyaXMiLDQ4Ljg3LDIuMzNdLFsiU2FudGlhZ28iLC0zMy40NSwtNzAuNjddLFsiS29sa2F0YSIsMjIuNDksODguMzJdLFsiUmlvIGRlIEphbmVpcm8iLC0yMi45MywtNDMuMjNdLFsiU8OjbyBQYXVsbyIsLTIzLjU2LC00Ni42M10sWyJTeWRuZXkiLC0zMy45MiwxNTEuMTldLFsiU2luZ2Fwb3JlIiwxLjI5LDEwMy44Nl0sWyJIb25nIEtvbmciLDIyLjMsMTE0LjE5XV0=';
    }
}
?>
