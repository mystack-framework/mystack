<?php

/**
 * ============================================================================
 * Class: PHEM
 * Title: Email Operations Manager
 * ============================================================================
 * 
 * Native SMTP, IMAP, and POP3 mail operations library. Facilitates robust email sending, receiving, and parsing without relying on heavy external mailer libraries.
 * 
 * Features:
 * - Native SMTP sending with TLS/SSL support.
 * - IMAP/POP3 mailbox reading and parsing.
 * - HTML email templating and attachments.
 * 
 * Usage Example:
 * ```php
 * PHEM::send('user@example.com', 'Welcome!', 'Hello from MyStack');
 * ```
 * 
 * @package    MyStack
 * @author     Sakibur Rahman (@sakibweb)
 * @published  https://github.com/mystack-framework
 * @web        https://mystack-framework.github.io
 * @license    Apache License 2.0
 * ============================================================================
 */



if (!defined('NL')) {
    define('NL', "\r\n");
}
class PHEM {
    private static $smtpHost = '';
    private static $smtpPort = 0;
    private static $imapHost = '';
    private static $imapPort = 0;
    private static $popHost = '';
    private static $popPort = 0;
    private static $smtpSecure = '';
    private static $imapSecure = '';
    private static $popSecure = '';
    private static $smtpUsername = '';
    private static $smtpPassword = '';
    private static $imapUsername = '';
    private static $imapPassword = '';
    private static $popUsername = '';
    private static $popPassword = '';
    private static $imapFolder = 'INBOX';
    private static $popFolder = 'INBOX';
    private static $socket = null;
    private static $local = 'localhost';
    private static $log = array();
    private static $smtpServer = '';
    private static $imapServer = '';
    private static $popServer = '';

    private static function detectLocalHost(): string {
        $raw = !empty($_SERVER['HTTP_HOST'])
            ? (string) $_SERVER['HTTP_HOST']
            : (!empty($_SERVER['SERVER_NAME'])
                ? (string) $_SERVER['SERVER_NAME']
                : (!empty($_SERVER['SERVER_ADDR']) ? (string) $_SERVER['SERVER_ADDR'] : (php_uname('n') ?: 'localhost')));
        $raw = trim(preg_replace('/:\d+$/', '', $raw));
        $raw = preg_replace('/[^a-zA-Z0-9.\-]/', '', $raw);
        return $raw !== '' ? $raw : 'localhost';
    }

    private static function stripTransportPrefix(string $host): string {
        return preg_replace('#^(?:tcp|ssl|tls)://#i', '', trim($host));
    }

    private static function cleanHostName(string $host): string {
        return trim(self::stripTransportPrefix($host));
    }

    public static function getLog(): array {
        return self::$log;
    }

    /**
     * Configure SMTP settings.
     *
     * @param string $smtpHost SMTP server hostname.
     * @param int $smtpPort SMTP server port.
     * @param string $smtpSecure Security protocol ('tls', 'ssl', or ''/'none').
     */
    public static function smtp($smtpHost, $smtpPort, $smtpSecure = 'tls') {
        $cleanHost = self::cleanHostName((string) $smtpHost);
        self::$smtpHost = $cleanHost;
        self::$smtpPort = (int) $smtpPort;
        self::$smtpSecure = strtolower(trim((string) $smtpSecure));
        if (self::$smtpSecure === 'none') {
            self::$smtpSecure = '';
        }

        self::$smtpServer = $cleanHost;
        if (self::$smtpSecure === 'tls' || self::$smtpSecure === '') {
            self::$smtpServer = 'tcp://' . $cleanHost;
        }
        if (self::$smtpSecure === 'ssl') {
            self::$smtpServer = 'ssl://' . $cleanHost;
        }

        self::$local = self::detectLocalHost();
    }

    /**
     * Configure IMAP settings.
     *
     * @param string $imapHost IMAP server hostname.
     * @param int $imapPort IMAP server port.
     * @param string $imapSecure Security protocol (e.g., '/ssl', '/tls', 'ssl', 'tls', 'none').
     * @param string $folder Mailbox folder (default: 'INBOX').
     */
    public static function imap($imapHost, $imapPort, $imapSecure = '/ssl', $folder = 'INBOX') {
        self::$imapHost = self::cleanHostName((string) $imapHost);
        self::$imapPort = (int) $imapPort;
        self::$imapSecure = (string) $imapSecure;
        self::$imapFolder = trim((string) $folder) ?: 'INBOX';

        $flag = self::$imapSecure;
        if ($flag !== '' && $flag[0] !== '/') {
            $norm = strtolower($flag);
            $flag = ($norm === 'none' || $norm === 'plain') ? '/notls' : '/' . $norm;
        }
        self::$imapServer = '{' . self::$imapHost . ':' . self::$imapPort . $flag . '}' . self::$imapFolder;
    }

    /**
     * Configure POP3 settings.
     *
     * @param string $popHost POP3 server hostname.
     * @param int $popPort POP3 server port.
     * @param string $popSecure Security protocol (e.g., '/ssl', '/tls', '/pop3/ssl', 'ssl', 'none').
     * @param string $folder Mailbox folder (default: 'INBOX').
     */
    public static function pop($popHost, $popPort, $popSecure = '/pop3/ssl', $folder = 'INBOX') {
        self::$popHost = self::cleanHostName((string) $popHost);
        self::$popPort = (int) $popPort;
        self::$popSecure = (string) $popSecure;
        self::$popFolder = trim((string) $folder) ?: 'INBOX';

        $flag = self::$popSecure;
        if ($flag !== '' && $flag[0] !== '/') {
            $norm = strtolower($flag);
            $flag = ($norm === 'none' || $norm === 'plain') ? '/pop3/notls' : '/pop3/' . $norm;
        }
        self::$popServer = '{' . self::$popHost . ':' . self::$popPort . $flag . '}' . self::$popFolder;
    }

    /**
     * Set SMTP login credentials.
     *
     * @param string $username SMTP username.
     * @param string $password SMTP password.
     */
    public static function smtpLogin($username, $password) {
        self::$smtpUsername = $username;
        self::$smtpPassword = $password;
    }

    /**
     * Set IMAP login credentials.
     *
     * @param string $username IMAP username.
     * @param string $password IMAP password.
     */
    public static function imapLogin($username, $password) {
        self::$imapUsername = $username;
        self::$imapPassword = $password;
    }

    /**
     * Set POP3 login credentials.
     *
     * @param string $username POP3 username.
     * @param string $password POP3 password.
     */
    public static function popLogin($username, $password) {
        self::$popUsername = $username;
        self::$popPassword = $password;
    }

    /**
     * Retrieve emails using SMTP settings (alias for IMAP get).
     *
     * @param string $filter Search filter criteria.
     * @param int $limit Number of emails to retrieve.
     * @return array Retrieved emails.
     */
    public static function smtpGet($filter = 'ALL', $limit = 20) {
        return self::imapGet($filter, $limit);
    }

    /**
     * Send an email using IMAP settings (alias for SMTP send).
     *
     * @param string $from Sender's email address.
     * @param string $name Sender's name.
     * @param string $to Recipient's email address.
     * @param string $cc CC email addresses.
     * @param string $bcc BCC email addresses.
     * @param string $subject Email subject.
     * @param string $message Email message body.
     * @return bool True on success, false on failure.
     */
    public static function imapSend($from, $name, $to, $cc, $bcc, $subject, $message) {
        return self::smtpSend($from, $name, $to, $cc, $bcc, $subject, $message);
    }

    /**
     * Send an email using POP3 settings (alias for SMTP send).
     *
     * @param string $from Sender's email address.
     * @param string $name Sender's name.
     * @param string $to Recipient's email address.
     * @param string $cc CC email addresses.
     * @param string $bcc BCC email addresses.
     * @param string $subject Email subject.
     * @param string $message Email message body.
     * @return bool True on success, false on failure.
     */
    public static function popSend($from, $name, $to, $cc, $bcc, $subject, $message) {
        return self::smtpSend($from, $name, $to, $cc, $bcc, $subject, $message);
    }

    /**
     * Retrieve emails using IMAP settings (`ext-imap` with automatic native TCP/SSL socket fallback).
     *
     * @param string $filter Search filter criteria (ALL, UNSEEN, FROM:x, SUBJECT:x, etc.).
     * @param int $limit Number of emails to retrieve.
     * @param array $options Optional keys: folder, verify_peer, timeout.
     * @return array Retrieved emails.
     */
    public static function imapGet($filter = 'ALL', $limit = 20, array $options = []) {
        self::$log = [];
        $limit = max(1, min(100, (int) $limit));
        $folder = trim((string) ($options['folder'] ?? self::$imapFolder ?: 'INBOX'));

        if (function_exists('imap_open') && empty($options['force_socket'])) {
            $server = self::$imapServer;
            $folder = str_replace(["\r", "\n", "{", "}"], '', $folder);
            if ($folder !== '' && preg_match('/^(\{[^}]+\})/', $server, $sm)) {
                $server = $sm[1] . $folder;
            }
            $inbox = @imap_open($server, (string) self::$imapUsername, (string) self::$imapPassword);
            if ($inbox) {
                try {
                    if (strpos((string) $filter, ":") !== false) {
                        [$pre, $end] = explode(":", (string) $filter, 2);
                        $pre = strtolower(trim($pre));
                    } else {
                        $pre = strtolower(trim((string) $filter));
                        $end = "";
                    }
                    $searchCriteria = self::getSearchCriteria($pre, $end);
                    $emails = @imap_search($inbox, $searchCriteria, SE_UID);
                    if ($emails === false) {
                        return [];
                    }
                    $emails = array_slice(array_reverse($emails), 0, $limit);
                    $result = [];
                    foreach ($emails as $emailUID) {
                        $overview = @imap_fetch_overview($inbox, (string) $emailUID, FT_UID);
                        $struct = @imap_fetchstructure($inbox, (int) $emailUID, FT_UID);
                        $rawHeader = @imap_fetchheader($inbox, (int) $emailUID, FT_UID);
                        [$bodyText, $bodyHtml] = self::extractImapExtBody($inbox, (int) $emailUID, $struct);
                        $ov = $overview[0] ?? (object) [];
                        $result[] = [
                            'uid' => (int) $emailUID,
                            'subject' => self::decodeMimeText((string) ($ov->subject ?? '')),
                            'from' => self::decodeMimeText((string) ($ov->from ?? '')),
                            'to' => self::decodeMimeText((string) ($ov->to ?? '')),
                            'date' => (string) ($ov->date ?? ''),
                            'seen' => !empty($ov->seen),
                            'flagged' => !empty($ov->flagged),
                            'html' => $bodyHtml,
                            'text' => $bodyText,
                            'message' => $bodyHtml !== '' ? $bodyHtml : $bodyText,
                            'headers' => (string) $rawHeader,
                        ];
                    }
                    return $result;
                } finally {
                    @imap_close($inbox);
                }
            }
            self::$log[] = 'ext-imap failed (' . (string) @imap_last_error() . '), trying native socket fallback...';
        }

        return self::nativeImapFetch((string) $filter, $limit, $options);
    }

    /**
     * Retrieve emails using POP3 settings (`ext-imap` or automatic native TCP/SSL socket fallback).
     *
     * @param string $filter Search filter criteria.
     * @param int $limit Number of emails to retrieve.
     * @param array $options Optional keys: verify_peer, timeout.
     * @return array Retrieved emails.
     */
    public static function popGet($filter = 'ALL', $limit = 20, array $options = []) {
        self::$log = [];
        $limit = max(1, min(100, (int) $limit));

        if (function_exists('imap_open') && empty($options['force_socket'])) {
            $inbox = @imap_open(self::$popServer, (string) self::$popUsername, (string) self::$popPassword);
            if ($inbox) {
                try {
                    $num = (int) @imap_num_msg($inbox);
                    if ($num <= 0) {
                        return [];
                    }
                    $start = max(1, $num - $limit + 1);
                    $result = [];
                    for ($msgNo = $num; $msgNo >= $start; $msgNo--) {
                        $overview = @imap_fetch_overview($inbox, (string) $msgNo);
                        $rawHeader = (string) @imap_fetchheader($inbox, $msgNo);
                        $rawBody = (string) @imap_body($inbox, $msgNo);
                        $parsed = self::parseRawEmail($rawHeader . "\r\n" . $rawBody);
                        $ov = $overview[0] ?? (object) [];
                        $subj = self::decodeMimeText((string) ($ov->subject ?? $parsed['subject']));
                        $from = self::decodeMimeText((string) ($ov->from ?? $parsed['from']));
                        if (!self::matchesLocalFilter($filter, $subj, $from, $parsed['message'])) {
                            continue;
                        }
                        $result[] = [
                            'uid' => $msgNo,
                            'subject' => $subj,
                            'from' => $from,
                            'to' => $parsed['to'],
                            'date' => (string) ($ov->date ?? $parsed['date']),
                            'html' => $parsed['html'],
                            'text' => $parsed['text'],
                            'message' => $parsed['message'],
                            'headers' => $rawHeader,
                        ];
                    }
                    return $result;
                } finally {
                    @imap_close($inbox);
                }
            }
            self::$log[] = 'ext-imap POP3 failed (' . (string) @imap_last_error() . '), trying native POP3 socket fallback...';
        }

        return self::nativePopFetch((string) $filter, $limit, $options);
    }

    /**
     * Generate search criteria based on the filter key and value.
     *
     * @param string $key Filter key.
     * @param string $value Filter value.
     * @return string IMAP search criteria.
     */
    protected static function getSearchCriteria($key, $value) {
        switch ($key) {
            case 'unread':
            case 'unseen':
                return 'UNSEEN';
            case 'read':
            case 'seen':
                return 'SEEN';
            case 'latest':
                return 'ALL';
            case 'important':
            case 'starred':
                return 'FLAGGED';
            case 'spam':
                return 'KEYWORD "Junk"';
            case 'snoozed':
                return 'KEYWORD "Snoozed"';
            case 'draft':
                return 'DRAFT';
            case 'trash':
            case 'deleted':
                return 'DELETED';
            case 'social':
                return 'KEYWORD "Social"';
            case 'updates':
                return 'KEYWORD "Updates"';
            case 'forums':
                return 'KEYWORD "Forums"';
            case 'promotions':
                return 'KEYWORD "Promotions"';
            case 'all':
                return 'ALL';
            case 'bcc':
                return 'BCC "' . $value . '"';
            case 'cc':
                return 'CC "' . $value . '"';
            case 'before':
                return 'BEFORE "' . $value . '"';
            case 'from':
                return 'FROM "' . $value . '"';
            case 'to':
                return 'TO "' . $value . '"';
            case 'subject':
                return 'SUBJECT "' . $value . '"';
            case 'body':
                return 'BODY "' . $value . '"';
            case 'text':
                return 'TEXT "' . $value . '"';
            case 'on':
                return 'ON "' . $value . '"';
            case 'since':
                return 'SINCE "' . $value . '"';
            case 'unkeyword':
                return 'UNKEYWORD "' . $value . '"';
            case 'answered':
                return 'ANSWERED';
            case 'unanswered':
                return 'UNANSWERED';
            case 'undeleted':
                return 'UNDELETED';
            case 'flagged':
                return 'FLAGGED';
            case 'unflagged':
                return 'UNFLAGGED';
            case 'new':
                return 'NEW';
            case 'old':
                return 'OLD';
            case 'recent':
                return 'RECENT';
            default:
                return 'ALL';
        }
    }

    /**
     * Quick-send helper matching docblock signature (`PHEM::send($to, $subject, $message, $options)`).
     * Automatically loads saved Mail Studio profile if `PHEM::smtp()` has not been configured yet.
     */
    public static function send($to, string $subject, string $message, array $options = []): array {
        if (empty(self::$smtpHost) || (int) self::$smtpPort <= 0) {
            self::loadSavedProfile('smtp');
        }
        $saved = self::getSavedProfiles();
        $from = (string) ($options['from'] ?? ($saved['smtp']['from_email'] ?? '') ?: self::$smtpUsername);
        $name = (string) ($options['name'] ?? ($saved['smtp']['from_name'] ?? 'MyStack'));
        $cc = $options['cc'] ?? '';
        $bcc = $options['bcc'] ?? '';
        if (!empty($options['vars']) && is_array($options['vars'])) {
            $message = self::renderTemplate($message, $options['vars']);
            $subject = self::renderTemplate($subject, $options['vars'], false);
        }
        return self::smtpSend($from, $name, $to, $cc, $bcc, $subject, $message, $options);
    }

    /**
     * Send an email using SMTP settings.
     *
     * @param string $from Sender's email address.
     * @param string $name Sender's name.
     * @param string|array $to Recipient email address(es).
     * @param string|array $cc CC email address(es).
     * @param string|array $bcc BCC email address(es).
     * @param string $subject Email subject.
     * @param string $message Email message body (plain text or HTML).
     * @param array $options Optional keys: reply_to, alt_text, attachments, headers, verify_peer, timeout.
     * @return array Status, message, duration_ms, and redacted SMTP debug log (`data`).
     */
    public static function smtpSend($from, $name, $to, $cc, $bcc, $subject, $message, array $options = []) {
        self::$log = [];
        $t0 = microtime(true);
        try {
            if (empty(self::$smtpHost) || (int) self::$smtpPort <= 0) {
                throw new \InvalidArgumentException('SMTP host and port must be configured via PHEM::smtp() before sending.');
            }
            if ((string) self::$local === '') {
                self::$local = self::detectLocalHost();
            }
            self::assertHeaderSafe((string) $name, 'sender name');
            self::assertHeaderSafe((string) $subject, 'subject');
            $fromEmail = self::validateEmail((string) $from);
            $recipients = array_values(array_unique(array_merge(
                self::extractEmails($to),
                self::extractEmails($cc),
                self::extractEmails($bcc)
            )));
            if ($recipients === []) {
                throw new \InvalidArgumentException('At least one valid recipient address is required.');
            }

            $headers = self::prepareHeaders($from, $name, $to, $cc, $bcc, $subject, $message, $options);
            $mailfrom = '<' . $fromEmail . '>';
            $timeout = max(3, min(60, (int) ($options['timeout'] ?? 30)));
            $verifyPeer = array_key_exists('verify_peer', $options) ? (bool) $options['verify_peer'] : true;

            self::$socket = self::openSmtpSocket(
                (string) self::$smtpServer,
                (string) self::$smtpHost,
                (int) self::$smtpPort,
                $timeout,
                $verifyPeer,
                $errno,
                $errstr
            );
            if (!self::$socket) {
                return [
                    'status' => false,
                    'message' => 'Socket connection error: ' . ($errstr ?: 'Connection failed') . ($errno ? " (#{$errno})" : ''),
                    'data' => self::$log,
                    'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
                ];
            }

            self::response('220', $timeout);
            $ehlo = self::logreq('EHLO ' . self::$local, '250', $timeout);

            if (self::$smtpSecure === 'tls') {
                self::logreq('STARTTLS', '220', $timeout);
                stream_context_set_option(self::$socket, 'ssl', 'verify_peer', $verifyPeer);
                stream_context_set_option(self::$socket, 'ssl', 'verify_peer_name', $verifyPeer);
                stream_context_set_option(self::$socket, 'ssl', 'peer_name', self::$smtpHost);
                if (@stream_socket_enable_crypto(self::$socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('Unable to establish a verified TLS connection to the SMTP server.');
                }
                self::$log[] = '[TLS] Encrypted channel established (peer_name=' . self::$smtpHost . ')';
                $ehlo = self::logreq('EHLO ' . self::$local, '250', $timeout);
            }

            $userStr = (string) self::$smtpUsername;
            $passStr = (string) self::$smtpPassword;
            if ($userStr !== '' || $passStr !== '') {
                $usePlain = preg_match('/AUTH[^\r\n]*\bPLAIN\b/i', $ehlo) === 1
                    && preg_match('/AUTH[^\r\n]*\bLOGIN\b/i', $ehlo) !== 1;
                if ($usePlain) {
                    self::$log[] = 'C: AUTH PLAIN [credentials redacted]';
                    $plainB64 = base64_encode("\0" . $userStr . "\0" . $passStr);
                    self::request('AUTH PLAIN ' . $plainB64, '235', $timeout);
                } else {
                    self::logreq('AUTH LOGIN', '334', $timeout);
                    self::$log[] = 'C: [SMTP username redacted]';
                    self::request(base64_encode($userStr), '334', $timeout);
                    self::$log[] = 'C: [SMTP password redacted]';
                    self::request(base64_encode($passStr), '235', $timeout);
                }
            } else {
                self::$log[] = '[AUTH skipped — anonymous/no-auth relay]';
            }

            self::logreq('MAIL FROM: ' . $mailfrom, '250', $timeout);
            foreach ($recipients as $recipient) {
                self::logreq('RCPT TO: <' . $recipient . '>', '250', $timeout);
            }

            self::logreq('DATA', '354', $timeout);
            self::$log[] = 'C: [MIME message payload; bytes=' . strlen($headers) . ']';
            self::request($headers, '250', $timeout);

            self::logreq('QUIT', '221', $timeout);
            fclose(self::$socket);
            self::$socket = null;

            return [
                'status' => true,
                'message' => 'Email sent successfully',
                'data' => self::$log,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            if (is_resource(self::$socket)) {
                @fclose(self::$socket);
                self::$socket = null;
            }
            return [
                'status' => false,
                'message' => 'Failed to send email: ' . $e->getMessage(),
                'data' => self::$log,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        }
    }

    /**
     * Test SMTP, IMAP, or POP3 server connectivity & authentication without sending an email.
     */
    public static function testConnection(string $protocol = 'smtp', array $cfg = []): array {
        $proto = strtolower(trim($protocol));
        if ($proto === 'imap') {
            return self::testImapConnection($cfg);
        }
        if ($proto === 'pop' || $proto === 'pop3') {
            return self::testPopConnection($cfg);
        }
        return self::testSmtpConnection($cfg);
    }

    public static function testSmtpConnection(array $cfg = []): array {
        self::$log = [];
        $t0 = microtime(true);
        $steps = [];
        $host = self::cleanHostName((string) ($cfg['host'] ?? self::$smtpHost));
        $port = (int) ($cfg['port'] ?? self::$smtpPort);
        $secure = strtolower(trim((string) ($cfg['secure'] ?? self::$smtpSecure)));
        if ($secure === 'none') $secure = '';
        $user = (string) ($cfg['username'] ?? self::$smtpUsername);
        $pass = (string) ($cfg['password'] ?? self::$smtpPassword);
        $timeout = max(3, min(30, (int) ($cfg['timeout'] ?? 12)));
        $verifyPeer = array_key_exists('verify_peer', $cfg) ? (bool) $cfg['verify_peer'] : true;
        $local = self::detectLocalHost();

        if ($host === '' || $port <= 0) {
            return ['ok' => false, 'protocol' => 'smtp', 'error' => 'SMTP host and port are required.', 'steps' => [], 'transcript' => [], 'duration_ms' => 0];
        }

        $target = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host;
        $sock = null;
        try {
            $sock = self::openSmtpSocket($target, $host, $port, $timeout, $verifyPeer, $errno, $errstr);
            if (!$sock) {
                $steps[] = ['step' => 'TCP Connect', 'ok' => false, 'detail' => $errstr ?: "Error #{$errno}"];
                return ['ok' => false, 'protocol' => 'smtp', 'error' => 'TCP connection failed: ' . ($errstr ?: $errno), 'steps' => $steps, 'transcript' => self::$log, 'duration_ms' => round((microtime(true) - $t0) * 1000, 2)];
            }
            self::$socket = $sock;
            $steps[] = ['step' => 'TCP Connect', 'ok' => true, 'detail' => "{$host}:{$port} ({$secure})"];

            $banner = self::response('220', $timeout);
            $steps[] = ['step' => 'SMTP Banner (220)', 'ok' => true, 'detail' => trim(strtok($banner, "\r\n"))];

            $ehlo = self::logreq('EHLO ' . $local, '250', $timeout);
            $steps[] = ['step' => 'EHLO Handshake', 'ok' => true, 'detail' => $local];

            if ($secure === 'tls') {
                self::logreq('STARTTLS', '220', $timeout);
                stream_context_set_option($sock, 'ssl', 'verify_peer', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'peer_name', $host);
                if (@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    $steps[] = ['step' => 'STARTTLS Negotiation', 'ok' => false, 'detail' => 'TLS verification/handshake failed'];
                    return ['ok' => false, 'protocol' => 'smtp', 'error' => 'STARTTLS handshake failed (peer_name=' . $host . ').', 'steps' => $steps, 'transcript' => self::$log, 'duration_ms' => round((microtime(true) - $t0) * 1000, 2)];
                }
                self::$log[] = '[TLS] Verified encrypted channel established (peer_name=' . $host . ')';
                $steps[] = ['step' => 'STARTTLS Crypto', 'ok' => true, 'detail' => 'TLS active (peer=' . $host . ')'];
                $ehlo = self::logreq('EHLO ' . $local, '250', $timeout);
            }

            if ($user !== '' || $pass !== '') {
                $usePlain = preg_match('/AUTH[^\r\n]*\bPLAIN\b/i', $ehlo) === 1
                    && preg_match('/AUTH[^\r\n]*\bLOGIN\b/i', $ehlo) !== 1;
                if ($usePlain) {
                    self::$log[] = 'C: AUTH PLAIN [credentials redacted]';
                    self::request('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass), '235', $timeout);
                } else {
                    self::logreq('AUTH LOGIN', '334', $timeout);
                    self::$log[] = 'C: [SMTP username redacted]';
                    self::request(base64_encode($user), '334', $timeout);
                    self::$log[] = 'C: [SMTP password redacted]';
                    self::request(base64_encode($pass), '235', $timeout);
                }
                $steps[] = ['step' => 'SMTP Authentication', 'ok' => true, 'detail' => 'Authenticated as ' . $user];
            } else {
                $steps[] = ['step' => 'SMTP Authentication', 'ok' => true, 'detail' => 'Skipped (no credentials provided)'];
            }

            self::logreq('QUIT', '221', $timeout);
            @fclose($sock);
            self::$socket = null;

            return [
                'ok' => true,
                'protocol' => 'smtp',
                'steps' => $steps,
                'transcript' => self::$log,
                'capabilities' => array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", '', $ehlo))))),
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            if (is_resource($sock)) {
                @fclose($sock);
            }
            self::$socket = null;
            $steps[] = ['step' => 'Protocol Check', 'ok' => false, 'detail' => $e->getMessage()];
            return [
                'ok' => false,
                'protocol' => 'smtp',
                'error' => $e->getMessage(),
                'steps' => $steps,
                'transcript' => self::$log,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        }
    }

    public static function testImapConnection(array $cfg = []): array {
        self::$log = [];
        $t0 = microtime(true);
        $host = self::cleanHostName((string) ($cfg['host'] ?? self::$imapHost));
        $port = (int) ($cfg['port'] ?? (self::$imapPort ?: 993));
        $secure = strtolower(trim((string) ($cfg['secure'] ?? self::$imapSecure), "/ \t"));
        if ($secure === 'none' || $secure === 'notls') $secure = '';
        $user = (string) ($cfg['username'] ?? self::$imapUsername);
        $pass = (string) ($cfg['password'] ?? self::$imapPassword);
        $timeout = max(3, min(30, (int) ($cfg['timeout'] ?? 12)));
        $verifyPeer = array_key_exists('verify_peer', $cfg) ? (bool) $cfg['verify_peer'] : true;

        if ($host === '' || $port <= 0) {
            return ['ok' => false, 'protocol' => 'imap', 'error' => 'IMAP host and port are required.', 'steps' => [], 'transcript' => [], 'duration_ms' => 0];
        }

        $steps = [];
        $sock = self::openPlainOrSslSocket($host, $port, $secure, $timeout, $verifyPeer, $errno, $errstr);
        if (!$sock) {
            $steps[] = ['step' => 'TCP/SSL Connect', 'ok' => false, 'detail' => $errstr ?: "Error #{$errno}"];
            return ['ok' => false, 'protocol' => 'imap', 'error' => 'IMAP connect failed: ' . ($errstr ?: $errno), 'steps' => $steps, 'transcript' => self::$log, 'duration_ms' => round((microtime(true) - $t0) * 1000, 2)];
        }
        try {
            $greeting = self::imapReadGreeting($sock, $timeout);
            if ($greeting === '') {
                throw new \RuntimeException('IMAP server did not send greeting.');
            }
            $steps[] = ['step' => 'IMAP Greeting', 'ok' => true, 'detail' => trim(strtok($greeting, "\r\n"))];

            if ($secure === 'tls') {
                self::imapCmd($sock, 'A001', 'STARTTLS', $timeout);
                stream_context_set_option($sock, 'ssl', 'verify_peer', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'peer_name', $host);
                if (@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('IMAP STARTTLS negotiation failed.');
                }
                $steps[] = ['step' => 'IMAP STARTTLS', 'ok' => true, 'detail' => 'TLS active'];
            }

            if ($user !== '' || $pass !== '') {
                self::imapCmd($sock, 'A002', 'LOGIN ' . self::imapQuote($user) . ' ' . self::imapQuote($pass), $timeout, true);
                $steps[] = ['step' => 'IMAP Login', 'ok' => true, 'detail' => 'Logged in as ' . $user];
            }

            $listRaw = self::imapCmd($sock, 'A003', 'LIST "" "*"', $timeout);
            $folders = self::parseImapFolders($listRaw);
            $steps[] = ['step' => 'List Mailboxes', 'ok' => true, 'detail' => count($folders) . ' folder(s)'];

            self::imapCmd($sock, 'A004', 'LOGOUT', $timeout);
            @fclose($sock);
            return [
                'ok' => true,
                'protocol' => 'imap',
                'folders' => $folders,
                'steps' => $steps,
                'transcript' => self::$log,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            if (is_resource($sock)) @fclose($sock);
            $steps[] = ['step' => 'IMAP Protocol', 'ok' => false, 'detail' => $e->getMessage()];
            return ['ok' => false, 'protocol' => 'imap', 'error' => $e->getMessage(), 'steps' => $steps, 'transcript' => self::$log, 'duration_ms' => round((microtime(true) - $t0) * 1000, 2)];
        }
    }

    public static function testPopConnection(array $cfg = []): array {
        self::$log = [];
        $t0 = microtime(true);
        $host = self::cleanHostName((string) ($cfg['host'] ?? self::$popHost));
        $port = (int) ($cfg['port'] ?? (self::$popPort ?: 995));
        $secure = strtolower(trim(str_replace('pop3', '', (string) ($cfg['secure'] ?? self::$popSecure)), "/ \t"));
        if ($secure === 'none' || $secure === 'notls') $secure = '';
        $user = (string) ($cfg['username'] ?? self::$popUsername);
        $pass = (string) ($cfg['password'] ?? self::$popPassword);
        $timeout = max(3, min(30, (int) ($cfg['timeout'] ?? 12)));
        $verifyPeer = array_key_exists('verify_peer', $cfg) ? (bool) $cfg['verify_peer'] : true;

        if ($host === '' || $port <= 0) {
            return ['ok' => false, 'protocol' => 'pop3', 'error' => 'POP3 host and port are required.', 'steps' => [], 'transcript' => [], 'duration_ms' => 0];
        }

        $steps = [];
        $sock = self::openPlainOrSslSocket($host, $port, $secure, $timeout, $verifyPeer, $errno, $errstr);
        if (!$sock) {
            $steps[] = ['step' => 'TCP/SSL Connect', 'ok' => false, 'detail' => $errstr ?: "Error #{$errno}"];
            return ['ok' => false, 'protocol' => 'pop3', 'error' => 'POP3 connect failed: ' . ($errstr ?: $errno), 'steps' => $steps, 'transcript' => self::$log, 'duration_ms' => round((microtime(true) - $t0) * 1000, 2)];
        }
        try {
            $banner = self::popReadLine($sock, $timeout);
            $steps[] = ['step' => 'POP3 Greeting', 'ok' => true, 'detail' => trim($banner)];

            if ($secure === 'tls') {
                self::popCmd($sock, 'STLS', $timeout);
                stream_context_set_option($sock, 'ssl', 'verify_peer', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'peer_name', $host);
                if (@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('POP3 STLS negotiation failed.');
                }
                $steps[] = ['step' => 'POP3 STLS', 'ok' => true, 'detail' => 'TLS active'];
            }

            if ($user !== '') {
                $safePopUser = str_replace(["\r", "\n"], '', $user);
                $safePopPass = str_replace(["\r", "\n"], '', $pass);
                self::popCmd($sock, 'USER ' . $safePopUser, $timeout, true, 'C: USER [redacted]');
                self::popCmd($sock, 'PASS ' . $safePopPass, $timeout, true, 'C: PASS [redacted]');
                $steps[] = ['step' => 'POP3 Authentication', 'ok' => true, 'detail' => 'Authenticated as ' . $safePopUser];
            }

            $stat = self::popCmd($sock, 'STAT', $timeout);
            $msgCount = 0;
            if (preg_match('/^\+OK\s+(\d+)/', $stat, $sm)) {
                $msgCount = (int) $sm[1];
            }
            $steps[] = ['step' => 'Mailbox STAT', 'ok' => true, 'detail' => $msgCount . ' message(s)'];

            self::popCmd($sock, 'QUIT', $timeout);
            @fclose($sock);
            return [
                'ok' => true,
                'protocol' => 'pop3',
                'message_count' => $msgCount,
                'steps' => $steps,
                'transcript' => self::$log,
                'duration_ms' => round((microtime(true) - $t0) * 1000, 2),
            ];
        } catch (\Throwable $e) {
            if (is_resource($sock)) @fclose($sock);
            $steps[] = ['step' => 'POP3 Protocol', 'ok' => false, 'detail' => $e->getMessage()];
            return ['ok' => false, 'protocol' => 'pop3', 'error' => $e->getMessage(), 'steps' => $steps, 'transcript' => self::$log, 'duration_ms' => round((microtime(true) - $t0) * 1000, 2)];
        }
    }

    /**
     * Render `{{var}}` (HTML-escaped) and optional `{{{raw_var}}}` template placeholders.
     */
    public static function renderTemplate(string $template, array $vars = [], bool $escapeHtml = true): string {
        $out = preg_replace_callback('/\{\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}\}/', static function (array $m) use ($vars): string {
            $k = $m[1];
            return array_key_exists($k, $vars) && is_scalar($vars[$k]) ? (string) $vars[$k] : $m[0];
        }, $template) ?? $template;

        return preg_replace_callback('/\{\{\s*([a-zA-Z0-9_.-]+)(?:\|([^}]*))?\s*\}\}/', static function (array $m) use ($vars, $escapeHtml): string {
            $k = $m[1];
            $val = array_key_exists($k, $vars) && is_scalar($vars[$k])
                ? (string) $vars[$k]
                : ($m[2] ?? $m[0]);
            return $escapeHtml ? htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $val;
        }, $out) ?? $out;
    }

    /**
     * Strict heuristic email deliverability & spam risk checker (0-100 score; not live DNS/SpamAssassin).
     */
    public static function analyzeSpam(string $subject, string $html, array $meta = []): array {
        $score = 100;
        $checks = [];
        $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<(style|script)[^>]*>.*?</\1>#is', '', $html))));
        $plainWords = preg_match_all('/\b\w+\b/u', $text);
        $subjTrim = trim($subject);
        $subjLen = strlen($subjTrim);
        $preheader = trim((string) ($meta['preheader'] ?? ''));
        $bytesKb = round(strlen($html) / 1024, 1);

        $addCheck = static function (string $id, string $label, string $status, int $delta, string $tip, string $location = 'Global', string $fix = '') use (&$score, &$checks): void {
            $score = max(0, min(100, $score + $delta));
            $checks[] = [
                'id' => $id,
                'label' => $label,
                'status' => $status,
                'delta' => $delta,
                'tip' => $tip,
                'location' => $location,
                'fix' => $fix,
            ];
        };

        if ($subjLen === 0) {
            $addCheck('subject_empty', 'Subject Line', 'fail', -25, 'Subject is empty.', 'Subject', 'Write a concise, descriptive 25-60 char subject.');
        } elseif ($subjLen < 8) {
            $addCheck('subject_short', 'Subject Specificity', 'warn', -6, "Only {$subjLen} chars — overly short subjects look vague to filters.", 'Subject', 'Expand to 25-60 meaningful characters.');
        } elseif ($subjLen > 78) {
            $addCheck('subject_len', 'Subject Length', 'fail', -12, "Subject is {$subjLen} chars; exceeds desktop & mobile limits.", 'Subject', 'Shorten subject to <= 65 characters.');
        } elseif ($subjLen > 60) {
            $addCheck('subject_len', 'Subject Length', 'warn', -5, "{$subjLen} chars — may truncate on mobile screens.", 'Subject', 'Trim below 60 characters for mobile.');
        } else {
            $addCheck('subject_len', 'Subject Length', 'pass', 0, "{$subjLen} chars — clean desktop & mobile fit.", 'Subject');
        }

        if ($subjTrim !== '' && preg_match('/^(re|fwd|fw)\s*:/i', $subjTrim)) {
            $addCheck('subject_fake_reply', 'Deceptive Reply Prefix', 'fail', -12, 'Fake "Re:"/"Fwd:" prefixes trigger phishing filters.', 'Subject', 'Remove "Re:"/"Fwd:" unless replying to a real thread.');
        }

        if ($subjTrim !== '' && preg_match('/[A-Z]{5,}/', $subjTrim) && $subjTrim === strtoupper($subjTrim)) {
            $addCheck('subject_caps', 'ALL-CAPS Subject', 'fail', -15, 'All-uppercase subject looks like aggressive spam.', 'Subject', 'Convert to Sentence case or Title Case.');
        } elseif (substr_count($subjTrim, '!') >= 2 || substr_count($subjTrim, '?') >= 2 || str_contains($subjTrim, '$$$')) {
            $addCheck('subject_punct', 'Excessive Punctuation', 'warn', -10, 'Repeated !/? or $$$ signs trigger heuristic filters.', 'Subject', 'Use at most a single punctuation mark.');
        } else {
            $addCheck('subject_tone', 'Subject Tone', 'pass', 0, 'Natural capitalization and punctuation.', 'Subject');
        }

        if (array_key_exists('preheader', $meta)) {
            if ($preheader === '') {
                $addCheck('preheader', 'Inbox Preheader', 'warn', -5, 'Preheader snippet is empty — clients fall back to raw HTML/footer text.', 'Preheader', 'Add a 35-90 char summary complementary to the subject.');
            } elseif (strcasecmp($preheader, $subjTrim) === 0) {
                $addCheck('preheader', 'Duplicate Preheader', 'warn', -4, 'Preheader repeats the subject verbatim.', 'Preheader', 'Use distinct secondary context in the preheader.');
            } else {
                $addCheck('preheader', 'Inbox Preheader', 'pass', 0, strlen($preheader) . ' chars preheader set.', 'Preheader');
            }
        }

        $triggerWords = [
            'free money', 'act now', '100% free', 'winner', 'click below', 'urgent action',
            'claim now', 'wire transfer', 'no obligation', 'guaranteed', 'casino', 'viagra',
            'million dollars', 'earn extra cash', 'risk free', 'limited time only', 'buy direct',
            'double your', 'congratulations', 'account suspended', 'verify immediately', 'credit card required',
        ];
        $hay = strtolower($subjTrim . ' ' . $text);
        $foundTriggers = array_values(array_filter($triggerWords, static fn(string $w): bool => str_contains($hay, $w)));
        if ($foundTriggers !== []) {
            $pen = -min(30, count($foundTriggers) * 9);
            $addCheck('spam_words', 'Spam Trigger Phrases', count($foundTriggers) > 1 ? 'fail' : 'warn', $pen, 'Matched: ' . implode(', ', array_slice($foundTriggers, 0, 5)), 'Subject / Body', 'Replace promotional/urgency hype with factual phrasing.');
        } else {
            $addCheck('spam_words', 'Spam Trigger Phrases', 'pass', 0, 'No spam/phishing trigger phrases detected.', 'Subject & Body');
        }

        if (preg_match('/<\s*(?:script|iframe|object|embed)\b/i', $html)) {
            $addCheck('script_tag', 'Unsafe Active HTML', 'fail', -35, '<script>, <iframe>, or <object> detected — blocked or quarantined by mail servers.', 'HTML Markup', 'Remove active scripts/embeds immediately.');
        }
        if (preg_match('/<form\b/i', $html)) {
            $addCheck('form_tag', 'Embedded <form>', 'warn', -10, 'Most inbox clients block or warn on HTML <form> tags.', 'HTML Markup', 'Replace <form> with a tracked HTTPS button link.');
        }
        if (preg_match('/display\s*:\s*(?:flex|grid)|position\s*:\s*fixed/i', $html)) {
            $addCheck('email_css', 'Client CSS Compatibility', 'warn', -4, 'display:flex/grid or position:fixed breaks in Outlook desktop.', 'HTML Styles', 'Prefer table-based padding and align attributes.');
        }

        preg_match_all('/<img\b[^>]*>/i', $html, $imgs);
        $imgCount = count($imgs[0] ?? []);
        $missingAlt = 0;
        $httpImgs = 0;
        foreach (($imgs[0] ?? []) as $imgTag) {
            if (!preg_match('/\balt\s*=\s*["\'][^"\']+["\']/i', $imgTag)) {
                $missingAlt++;
            }
            if (preg_match('/\bsrc\s*=\s*["\']http:\/\//i', $imgTag)) {
                $httpImgs++;
            }
        }
        if ($imgCount > 0 && $plainWords < 35) {
            $addCheck('img_ratio', 'Image-to-Text Ratio', 'warn', -14, "Only {$plainWords} words alongside {$imgCount} image(s); image-heavy emails trigger filters.", 'Body Content', 'Add >= 40 descriptive plain text words.');
        } elseif ($plainWords < 12) {
            $addCheck('img_ratio', 'Content Depth', 'warn', -8, "Very low text content ({$plainWords} words).", 'Body Content', 'Include clear greeting, context, and action details.');
        } else {
            $addCheck('img_ratio', 'Text & Image Balance', 'pass', 0, "{$plainWords} words, {$imgCount} image(s).", 'Body Content');
        }
        if ($missingAlt > 0) {
            $addCheck('img_alt', 'Image Alt Attributes', 'warn', -min(12, $missingAlt * 5), "{$missingAlt} image(s) missing descriptive alt text.", 'Images', 'Set descriptive alt="..." on every image.');
        }

        preg_match_all('/\bhref\s*=\s*["\']([^"\']+)["\']/i', $html, $links);
        $allHrefs = $links[1] ?? [];
        $httpLinks = array_values(array_filter($allHrefs, static fn(string $u): bool => str_starts_with(strtolower($u), 'http://')));
        $shortOrIp = array_values(array_filter($allHrefs, static fn(string $u): bool => (bool) preg_match('#https?://(?:bit\.ly|tinyurl\.com|goo\.gl|t\.co|rb\.gy|\d+\.\d+\.\d+\.\d+)#i', $u)));
        if ($shortOrIp !== []) {
            $addCheck('short_links', 'Shortened / Raw-IP Links', 'fail', -15, 'Shorteners or IP URLs detected: ' . implode(', ', array_slice($shortOrIp, 0, 3)), 'Links', 'Replace with full branded HTTPS domain URLs.');
        }
        if ($httpLinks !== [] || $httpImgs > 0) {
            $totHttp = count($httpLinks) + $httpImgs;
            $addCheck('http_links', 'Insecure http:// URLs', 'warn', -12, "{$totHttp} plain http:// link/image URL(s) detected.", 'Links / Images', 'Upgrade all http:// URLs to https://.');
        } else {
            $addCheck('http_links', 'Link Transport Security', 'pass', 0, 'All links and media use HTTPS or safe schemes.', 'Links & Media');
        }

        if (preg_match('/\{\{\s*[a-zA-Z0-9_.-]+\s*\}\}/', $subjTrim . ' ' . $html)) {
            $addCheck('unresolved_vars', 'Unresolved Placeholders', 'fail', -12, 'Raw {{variable}} tokens found in rendered output.', 'Subject / Body', 'Supply preview/runtime values before sending.');
        }

        $isTransactional = !empty($meta['transactional']);
        $hasUnsub = stripos($html, 'unsubscribe') !== false;
        if (!$isTransactional && !$hasUnsub && $allHrefs !== []) {
            $addCheck('unsubscribe', 'Unsubscribe Footer', 'fail', -12, 'Non-transactional email with links is missing an Unsubscribe link.', 'Footer', 'Include an Unsubscribe block or check Transactional.');
        } else {
            $addCheck('unsubscribe', 'Footer Compliance', 'pass', 0, $hasUnsub ? 'Unsubscribe link present.' : 'Transactional exempt.', 'Footer');
        }

        if ($bytesKb >= 102.0) {
            $addCheck('size_kb', 'Email Size (Gmail Clip)', 'warn', -12, "HTML is {$bytesKb} KB (>= 102 KB Gmail clip threshold).", 'Global HTML', 'Trim unused blocks/CSS below 90 KB.');
        } else {
            $addCheck('size_kb', 'Payload Size', 'pass', 0, "{$bytesKb} KB — under 102 KB clip limit.", 'Global HTML');
        }

        $grade = $score >= 85 ? 'Clean' : ($score >= 65 ? 'Fair' : 'High Risk');
        return [
            'ok' => true,
            'heuristic' => true,
            'score' => $score,
            'grade' => $grade,
            'word_count' => $plainWords,
            'image_count' => $imgCount,
            'link_count' => count($allHrefs),
            'size_kb' => $bytesKb,
            'checks' => $checks,
        ];
    }

    private static function openSmtpSocket(string $server, string $host, int $port, int $timeout, bool $verifyPeer, &$errno = null, &$errstr = null) {
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => $verifyPeer,
                'verify_peer_name' => $verifyPeer,
                'peer_name' => $host,
            ],
        ]);
        $target = (preg_match('#^(?:tcp|ssl|tls)://#i', $server) ? $server : ('tcp://' . $server)) . ':' . $port;
        $sock = @stream_socket_client($target, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$sock) {
            return false;
        }
        stream_set_timeout($sock, $timeout);
        self::$log[] = "INFO: Connected {$target} (timeout={$timeout}s, verify_peer=" . ($verifyPeer ? 'true' : 'false') . ')';
        return $sock;
    }

    private static function openPlainOrSslSocket(string $host, int $port, string $secure, int $timeout, bool $verifyPeer, &$errno = null, &$errstr = null) {
        $scheme = ($secure === 'ssl') ? 'ssl://' : 'tcp://';
        $ctx = stream_context_create([
            'ssl' => [
                'verify_peer' => $verifyPeer,
                'verify_peer_name' => $verifyPeer,
                'peer_name' => $host,
            ],
        ]);
        $sock = @stream_socket_client($scheme . $host . ':' . $port, $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT, $ctx);
        if ($sock) {
            stream_set_timeout($sock, $timeout);
            self::$log[] = "INFO: Connected {$scheme}{$host}:{$port}";
        }
        return $sock;
    }

    /**
     * Prepare email headers and MIME body (supports plain, HTML multipart/alternative, Reply-To, custom headers, and attachments).
     */
    private static function prepareHeaders($from, $name, $to, $cc, $bcc, $subject, $message, array $options = []) {
        $headers = array();
        $headers[] = 'Date: ' . date('r');
        $headers[] = 'To: ' . self::formatAddressList($to);
        $fromEmail = self::validateEmail((string) $from);
        $headers[] = 'From: ' . self::formatAddress(array($fromEmail, $name));
        if (!empty($cc)) $headers[] = 'Cc: ' . self::formatAddressList($cc);
        if (!empty($options['reply_to'])) {
            $replyTo = self::validateEmail((string) $options['reply_to']);
            $headers[] = 'Reply-To: <' . $replyTo . '>';
        }
        if (!empty($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $hk => $hv) {
                $hkStr = trim((string) $hk);
                $hvStr = trim((string) $hv);
                if ($hkStr === '' || preg_match('/^(from|to|cc|bcc|subject|content-type|mime-version|content-transfer-encoding)$/i', $hkStr)) {
                    continue;
                }
                self::assertHeaderSafe($hkStr, 'header name');
                self::assertHeaderSafe($hvStr, 'header value');
                $headers[] = $hkStr . ': ' . $hvStr;
            }
        }
        $headers[] = 'Subject: ' . '=?UTF-8?B?' . base64_encode((string) $subject) . '?=';
        $headers[] = 'Message-ID: ' . self::generateMessageID();
        $headers[] = 'X-Mailer: ' . 'MyStack-PHEM/' . PHP_VERSION;
        $headers[] = 'MIME-Version: 1.0';

        $attachments = is_array($options['attachments'] ?? null) ? $options['attachments'] : [];
        $msgStr = (string) $message;
        $isHtml = self::isHtmlContent($msgStr) || !empty($options['is_html']);
        $altText = (string) ($options['alt_text'] ?? '');
        if ($isHtml && $altText === '') {
            $altText = trim(html_entity_decode(strip_tags(preg_replace('#<(style|script)[^>]*>.*?</\1>#is', '', $msgStr)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($altText === '') $altText = 'View HTML email content.';
        }

        if ($attachments !== []) {
            $mixedBoundary = '==PHEM_Mixed_' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"';
            $headers[] = '';
            $headers[] = '--' . $mixedBoundary;
            if ($isHtml) {
                $headers[] = self::buildAlternativePart($altText, $msgStr);
            } else {
                $headers[] = 'Content-Type: text/plain; charset=UTF-8';
                $headers[] = 'Content-Transfer-Encoding: base64';
                $headers[] = '';
                $headers[] = chunk_split(base64_encode($msgStr), 76, NL);
            }
            foreach ($attachments as $att) {
                if (!is_array($att)) continue;
                $rawBytes = null;
                $attName = '';
                if (isset($att['content']) && is_string($att['content'])) {
                    $rawBytes = $att['content'];
                    $attName = (string) ($att['name'] ?? 'attachment.bin');
                } elseif (!empty($att['base64']) && is_string($att['base64'])) {
                    $decoded = base64_decode($att['base64'], true);
                    if ($decoded !== false) {
                        $rawBytes = $decoded;
                        $attName = (string) ($att['name'] ?? 'attachment.bin');
                    }
                } elseif (!empty($att['path']) && is_string($att['path']) && is_file($att['path']) && is_readable($att['path'])) {
                    $rawBytes = (string) file_get_contents($att['path']);
                    $attName = (string) ($att['name'] ?? basename($att['path']));
                }
                if ($rawBytes === null) continue;
                $safeName = preg_replace('/[^a-zA-Z0-9._\- ]/', '_', basename($attName)) ?: 'file.bin';
                $mime = preg_replace('/[\r\n;]/', '', (string) ($att['mime'] ?? 'application/octet-stream')) ?: 'application/octet-stream';
                $headers[] = '--' . $mixedBoundary;
                $headers[] = 'Content-Type: ' . $mime . '; name="' . $safeName . '"';
                $headers[] = 'Content-Transfer-Encoding: base64';
                $headers[] = 'Content-Disposition: attachment; filename="' . $safeName . '"';
                $headers[] = '';
                $headers[] = chunk_split(base64_encode($rawBytes), 76, NL);
            }
            $headers[] = '--' . $mixedBoundary . '--';
        } elseif ($isHtml) {
            $altBoundary = '==PHEM_Alt_' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"';
            $headers[] = '';
            $headers[] = '--' . $altBoundary;
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $headers[] = '';
            $headers[] = rtrim(chunk_split(base64_encode($altText), 76, NL));
            $headers[] = '--' . $altBoundary;
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: base64';
            $headers[] = '';
            $headers[] = rtrim(chunk_split(base64_encode($msgStr), 76, NL));
            $headers[] = '--' . $altBoundary . '--';
        } else {
            $headers[] = 'Content-Type: text/plain; charset=UTF-8';
            $headers[] = 'Content-Transfer-Encoding: 8bit';
            $headers[] = '';
            $msgNorm = preg_replace('/(?m)^\./', '..', str_replace(["\r\n", "\r"], "\n", $msgStr));
            $headers[] = str_replace("\n", NL, (string) $msgNorm);
        }

        $headers[] = '.';
        $payload = implode(NL, $headers);
        return $payload;
    }

    private static function isHtmlContent(string $body): bool {
        return preg_match('/<\s*(?:!DOCTYPE|html|head|body|table|tr|td|div|p|h[1-6]|a|img|ul|ol|li|br|hr|span|strong|b|em|i|section|article|header|footer)\b/i', $body) === 1;
    }

    private static function buildAlternativePart(string $plainText, string $htmlText): string {
        $altBoundary = '==PHEM_Alt_' . bin2hex(random_bytes(8));
        $parts = [
            'Content-Type: multipart/alternative; boundary="' . $altBoundary . '"',
            '',
            '--' . $altBoundary,
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($plainText), 76, NL)),
            '--' . $altBoundary,
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            rtrim(chunk_split(base64_encode($htmlText), 76, NL)),
            '--' . $altBoundary . '--',
        ];
        return implode(NL, $parts);
    }

    /**
     * Log the request and check the server response.
     *
     * @param string $cmd Command to be sent to the server.
     * @param string $code Expected response code.
     * @return string Server response text.
     */
    private static function logreq($cmd, $code, int $timeout = 30): string {
        self::$log[] = 'C: ' . $cmd;
        return self::request($cmd, $code, $timeout);
    }

    /**
     * Send a request to the server and check the response.
     */
    private static function request($cmd, $code, int $timeout = 30): string {
        $bytes = @fwrite(self::$socket, $cmd . NL);
        if ($bytes === false) {
            throw new \RuntimeException('Failed to write command to SMTP socket.');
        }
        return self::response($code, $timeout);
    }

    /**
     * Check the server response against the expected code.
     */
    private static function response($code, int $timeout = 30): string {
        stream_set_timeout(self::$socket, $timeout);
        $result = '';
        while (($line = fgets(self::$socket, 4096)) !== false) {
            $result .= $line;
            if (preg_match('/^(\d{3})([ -])/', $line, $match) && $match[2] === ' ') {
                break;
            }
            if (strlen($result) > 65536) {
                throw new \RuntimeException('SMTP response exceeded the safe size limit.');
            }
        }
        $meta = stream_get_meta_data(self::$socket);
        if (($meta['timed_out'] ?? false) === true) {
            throw new \RuntimeException('SMTP server response timed out.');
        }
        if ($result === '') throw new \RuntimeException('SMTP server closed the connection unexpectedly.');
        self::$log[] = 'S: ' . trim($result);
        if (substr($result, 0, 3) === (string) $code) return $result;
        throw new \RuntimeException('SMTP unexpected response (expected ' . $code . '): ' . trim(strtok($result, "\r\n")));
    }

    /**
     * Format email addresses.
     *
     * @param mixed $address Single email address or array of address and name.
     * @return string Formatted email address.
     */
    private static function formatAddress($address): string {
        if (is_string($address)) {
            return '<' . $address . '>';
        }
        if (is_array($address) && isset($address[0])) {
            $email = $address[0];
            $name = $address[1] ?? null;
            if ($name) {
                $encoded_name = '=?UTF-8?B?' . base64_encode($name) . '?=';
                return '"' . $encoded_name . '" <' . $email . '>';
            }
            return '<' . $email . '>';
        }
        return '';
    }

    private static function assertHeaderSafe(string $value, string $field): void {
        if (preg_match('/[\r\n]/', $value)) {
            throw new \InvalidArgumentException("Invalid {$field}: line breaks are not allowed.");
        }
    }

    private static function validateEmail(string $email): string {
        self::assertHeaderSafe($email, 'email address');
        $email = trim($email, " \t\n\r\0\x0B<>");
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException('Invalid email address.');
        }
        return $email;
    }

    private static function extractEmails($address): array {
        if ($address === null || $address === '') return [];
        if (is_string($address)) {
            $emails = [];
            foreach (preg_split('/[,;]+/', $address) ?: [] as $part) {
                $part = trim($part);
                if ($part === '') continue;
                if (preg_match('/<([^<>]+)>/', $part, $match)) $part = $match[1];
                $emails[] = self::validateEmail($part);
            }
            return $emails;
        }
        if (!is_array($address)) {
            throw new \InvalidArgumentException('Recipient address must be a string or array.');
        }
        if (isset($address[0]) && is_string($address[0]) && str_contains($address[0], '@')
            && (!isset($address[1]) || !is_string($address[1]) || !str_contains($address[1], '@'))) {
            return [self::validateEmail($address[0])];
        }
        $emails = [];
        foreach ($address as $item) $emails = array_merge($emails, self::extractEmails($item));
        return $emails;
    }

    private static function formatAddressList($addresses): string {
        return implode(', ', array_map(
            static fn(string $email): string => '<' . $email . '>',
            self::extractEmails($addresses)
        ));
    }

    /**
     * Generate a unique Message-ID.
     *
     * @return string Generated Message-ID.
     */
    private static function generateMessageID() {
        $microtimeInt = explode(' ', microtime())[1];
        
        return sprintf(
            "<%s.%s@%s>",
            base_convert($microtimeInt, 10, 36),
            base_convert(bin2hex(openssl_random_pseudo_bytes(8)), 16, 36),
            self::$local
        );
    }

    /**
     * Display the SMTP log safely as HTML.
     */
    public static function showLog() {
        echo '<pre>';
        echo '<b>SMTP Mail Transaction Log</b><br>';
        echo htmlspecialchars(print_r(self::$log, true), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        echo '</pre>';
    }

    /**
     * Native PHP Socket IMAP reader (works even without PHP ext-imap).
     */
    private static function nativeImapFetch(string $filter, int $limit, array $options = []): array {
        $host = self::cleanHostName((string) ($options['host'] ?? self::$imapHost));
        $port = (int) ($options['port'] ?? (self::$imapPort ?: 993));
        $secure = strtolower(trim((string) ($options['secure'] ?? self::$imapSecure), "/ \t"));
        if ($secure === 'none' || $secure === 'notls') $secure = '';
        $user = (string) ($options['username'] ?? self::$imapUsername);
        $pass = (string) ($options['password'] ?? self::$imapPassword);
        $folder = trim((string) ($options['folder'] ?? self::$imapFolder ?: 'INBOX'));
        $timeout = max(3, min(30, (int) ($options['timeout'] ?? 15)));
        $verifyPeer = array_key_exists('verify_peer', $options) ? (bool) $options['verify_peer'] : true;

        if ($host === '' || $port <= 0) {
            self::$log[] = 'IMAP host/port not configured.';
            return [];
        }

        $sock = self::openPlainOrSslSocket($host, $port, $secure, $timeout, $verifyPeer, $errno, $errstr);
        if (!$sock) {
            self::$log[] = 'IMAP connection error: ' . ($errstr ?: "Error #{$errno}");
            return [];
        }

        try {
            self::imapReadGreeting($sock, $timeout);
            if ($secure === 'tls') {
                self::imapCmd($sock, 'A001', 'STARTTLS', $timeout);
                stream_context_set_option($sock, 'ssl', 'verify_peer', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'peer_name', $host);
                if (@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('IMAP STARTTLS handshake failed.');
                }
            }
            if ($user !== '' || $pass !== '') {
                self::imapCmd($sock, 'A002', 'LOGIN ' . self::imapQuote($user) . ' ' . self::imapQuote($pass), $timeout, true);
            }
            self::imapCmd($sock, 'A003', 'SELECT ' . self::imapQuote($folder), $timeout);

            if (strpos($filter, ':') !== false) {
                [$pre, $end] = explode(':', $filter, 2);
                $pre = strtolower(trim($pre));
            } else {
                $pre = strtolower(trim($filter));
                $end = '';
            }
            $criteria = self::getSearchCriteria($pre, str_replace(['"', "\r", "\n"], ' ', trim($end)));
            $searchResp = self::imapCmd($sock, 'A004', 'SEARCH ' . $criteria, $timeout);

            $ids = [];
            if (preg_match('/^\*\s+SEARCH\s+(.+)$/mi', $searchResp, $sm)) {
                foreach (preg_split('/\s+/', trim($sm[1])) ?: [] as $idStr) {
                    if (ctype_digit($idStr)) $ids[] = (int) $idStr;
                }
            }
            if ($ids === []) {
                self::imapCmd($sock, 'A099', 'LOGOUT', $timeout);
                @fclose($sock);
                return [];
            }

            $ids = array_slice(array_reverse($ids), 0, $limit);
            $result = [];
            $seq = 5;
            foreach ($ids as $id) {
                $tag = 'A' . str_pad((string) $seq++, 3, '0', STR_PAD_LEFT);
                $rawFetch = self::imapCmd($sock, $tag, "FETCH {$id} (FLAGS RFC822)", $timeout, false, true);
                $rawEmail = self::extractImapLiteralBody($rawFetch);
                $parsed = self::parseRawEmail($rawEmail);
                $flagsStr = '';
                if (preg_match('/FLAGS\s*\(([^)]*)\)/i', $rawFetch, $fm)) {
                    $flagsStr = $fm[1];
                }
                $result[] = [
                    'uid' => $id,
                    'subject' => $parsed['subject'],
                    'from' => $parsed['from'],
                    'to' => $parsed['to'],
                    'date' => $parsed['date'],
                    'seen' => stripos($flagsStr, '\\Seen') !== false,
                    'flagged' => stripos($flagsStr, '\\Flagged') !== false,
                    'html' => $parsed['html'],
                    'text' => $parsed['text'],
                    'message' => $parsed['message'],
                    'headers' => $parsed['headers'],
                ];
            }

            self::imapCmd($sock, 'A999', 'LOGOUT', $timeout);
            @fclose($sock);
            return $result;
        } catch (\Throwable $e) {
            if (is_resource($sock)) @fclose($sock);
            self::$log[] = 'IMAP error: ' . $e->getMessage();
            return [];
        }
    }

    /**
     * Native PHP Socket POP3 reader (works without ext-imap).
     */
    private static function nativePopFetch(string $filter, int $limit, array $options = []): array {
        $host = self::cleanHostName((string) ($options['host'] ?? self::$popHost));
        $port = (int) ($options['port'] ?? (self::$popPort ?: 995));
        $secure = strtolower(trim(str_replace('pop3', '', (string) ($options['secure'] ?? self::$popSecure)), "/ \t"));
        if ($secure === 'none' || $secure === 'notls') $secure = '';
        $user = (string) ($options['username'] ?? self::$popUsername);
        $pass = (string) ($options['password'] ?? self::$popPassword);
        $timeout = max(3, min(30, (int) ($options['timeout'] ?? 15)));
        $verifyPeer = array_key_exists('verify_peer', $options) ? (bool) $options['verify_peer'] : true;

        if ($host === '' || $port <= 0) {
            self::$log[] = 'POP3 host/port not configured.';
            return [];
        }

        $sock = self::openPlainOrSslSocket($host, $port, $secure, $timeout, $verifyPeer, $errno, $errstr);
        if (!$sock) {
            self::$log[] = 'POP3 connection error: ' . ($errstr ?: "Error #{$errno}");
            return [];
        }

        try {
            self::popReadLine($sock, $timeout);
            if ($secure === 'tls') {
                self::popCmd($sock, 'STLS', $timeout);
                stream_context_set_option($sock, 'ssl', 'verify_peer', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'verify_peer_name', $verifyPeer);
                stream_context_set_option($sock, 'ssl', 'peer_name', $host);
                if (@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    throw new \RuntimeException('POP3 STLS handshake failed.');
                }
            }
            if ($user !== '') {
                $safePopUser = str_replace(["\r", "\n"], '', $user);
                $safePopPass = str_replace(["\r", "\n"], '', $pass);
                self::popCmd($sock, 'USER ' . $safePopUser, $timeout, true, 'C: USER [redacted]');
                self::popCmd($sock, 'PASS ' . $safePopPass, $timeout, true, 'C: PASS [redacted]');
            }
            $stat = self::popCmd($sock, 'STAT', $timeout);
            $count = 0;
            if (preg_match('/^\+OK\s+(\d+)/', $stat, $sm)) {
                $count = (int) $sm[1];
            }
            if ($count <= 0) {
                self::popCmd($sock, 'QUIT', $timeout);
                @fclose($sock);
                return [];
            }

            $result = [];
            $floor = max(1, $count - $limit + 1);
            for ($msgNo = $count; $msgNo >= $floor; $msgNo--) {
                $raw = self::popRetr($sock, $msgNo, $timeout);
                $parsed = self::parseRawEmail($raw);
                if (!self::matchesLocalFilter($filter, $parsed['subject'], $parsed['from'], $parsed['message'])) {
                    continue;
                }
                $result[] = [
                    'uid' => $msgNo,
                    'subject' => $parsed['subject'],
                    'from' => $parsed['from'],
                    'to' => $parsed['to'],
                    'date' => $parsed['date'],
                    'seen' => false,
                    'flagged' => false,
                    'html' => $parsed['html'],
                    'text' => $parsed['text'],
                    'message' => $parsed['message'],
                    'headers' => $parsed['headers'],
                ];
            }

            self::popCmd($sock, 'QUIT', $timeout);
            @fclose($sock);
            return $result;
        } catch (\Throwable $e) {
            if (is_resource($sock)) @fclose($sock);
            self::$log[] = 'POP3 error: ' . $e->getMessage();
            return [];
        }
    }

    private static function imapQuote(string $val): string {
        return '"' . str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', ''], $val) . '"';
    }

    private static function imapReadGreeting($sock, int $timeout): string {
        stream_set_timeout($sock, $timeout);
        $line = (string) fgets($sock, 4096);
        self::$log[] = 'S: ' . trim($line);
        if (!str_starts_with($line, '* OK') && !str_starts_with($line, '* PREAUTH')) {
            throw new \RuntimeException('Unexpected IMAP greeting: ' . trim($line));
        }
        return $line;
    }

    private static function imapCmd($sock, string $tag, string $cmd, int $timeout, bool $redactLog = false, bool $allowLarge = false): string {
        stream_set_timeout($sock, $timeout);
        self::$log[] = $redactLog ? "C: {$tag} LOGIN [credentials redacted]" : "C: {$tag} {$cmd}";
        fwrite($sock, "{$tag} {$cmd}\r\n");
        $buf = '';
        $maxBytes = $allowLarge ? 4194304 : 131072;
        while (($line = fgets($sock, 8192)) !== false) {
            $buf .= $line;
            if (preg_match('/^' . preg_quote($tag, '/') . '\s+(OK|NO|BAD)\b/i', $line, $m)) {
                $status = strtoupper($m[1]);
                self::$log[] = 'S: ' . trim($line);
                if ($status !== 'OK') {
                    throw new \RuntimeException('IMAP ' . $status . ': ' . trim($line));
                }
                return $buf;
            }
            if (strlen($buf) > $maxBytes) {
                throw new \RuntimeException('IMAP response exceeded buffer limit.');
            }
        }
        throw new \RuntimeException('IMAP server closed connection before tagged completion.');
    }

    private static function parseImapFolders(string $raw): array {
        $folders = [];
        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            if (preg_match('/^\*\s+LIST\s+\([^)]*\)\s+(?:"[^"]*"|NIL)\s+(.+)$/i', trim($line), $m)) {
                $name = trim($m[1]);
                $name = trim($name, "\"'");
                if ($name !== '' && !in_array($name, $folders, true)) {
                    $folders[] = $name;
                }
            }
        }
        return $folders !== [] ? $folders : ['INBOX'];
    }

    private static function extractImapLiteralBody(string $rawFetch): string {
        if (preg_match('/\{(\d+)\}\r?\n/s', $rawFetch, $m, PREG_OFFSET_CAPTURE)) {
            $len = (int) $m[1][0];
            $start = $m[0][1] + strlen($m[0][0]);
            return substr($rawFetch, $start, $len);
        }
        $lines = preg_split('/\r?\n/', $rawFetch) ?: [];
        if (count($lines) > 2) {
            array_shift($lines);
            array_pop($lines);
        }
        return implode("\r\n", $lines);
    }

    private static function popReadLine($sock, int $timeout): string {
        stream_set_timeout($sock, $timeout);
        $line = (string) fgets($sock, 4096);
        self::$log[] = 'S: ' . trim($line);
        if (!str_starts_with($line, '+OK')) {
            throw new \RuntimeException('POP3 error response: ' . trim($line));
        }
        return $line;
    }

    private static function popCmd($sock, string $cmd, int $timeout, bool $redact = false, string $maskMsg = ''): string {
        self::$log[] = $redact ? $maskMsg : ('C: ' . $cmd);
        fwrite($sock, $cmd . "\r\n");
        return self::popReadLine($sock, $timeout);
    }

    private static function popRetr($sock, int $msgNo, int $timeout): string {
        self::$log[] = "C: RETR {$msgNo}";
        fwrite($sock, "RETR {$msgNo}\r\n");
        self::popReadLine($sock, $timeout);
        $raw = '';
        while (($line = fgets($sock, 8192)) !== false) {
            if ($line === ".\r\n" || $line === ".\n") {
                break;
            }
            if (str_starts_with($line, '..')) {
                $line = substr($line, 1);
            }
            $raw .= $line;
            if (strlen($raw) > 4194304) {
                break;
            }
        }
        return $raw;
    }

    private static function extractImapExtBody($inbox, int $uid, $struct): array {
        if (!is_object($struct)) {
            $body = (string) @imap_body($inbox, $uid, FT_UID);
            return [$body, ''];
        }
        $plain = '';
        $html = '';
        if (empty($struct->parts)) {
            $raw = (string) @imap_body($inbox, $uid, FT_UID);
            $decoded = self::decodePartByEncoding($raw, (int) ($struct->encoding ?? 0));
            $sub = strtoupper((string) ($struct->subtype ?? 'PLAIN'));
            if ($sub === 'HTML') $html = $decoded;
            else $plain = $decoded;
            return [$plain, $html];
        }
        $walk = static function ($parts, string $prefix) use (&$walk, $inbox, $uid, &$plain, &$html): void {
            foreach ($parts as $idx => $part) {
                $num = $prefix === '' ? (string) ($idx + 1) : ($prefix . '.' . ($idx + 1));
                if (!empty($part->parts)) {
                    $walk($part->parts, $num);
                    continue;
                }
                if ((int) ($part->type ?? 0) === 0) {
                    $rawPart = (string) @imap_fetchbody($inbox, $uid, $num, FT_UID);
                    $dec = self::decodePartByEncoding($rawPart, (int) ($part->encoding ?? 0));
                    $sub = strtoupper((string) ($part->subtype ?? 'PLAIN'));
                    if ($sub === 'HTML' && $html === '') $html = $dec;
                    elseif ($sub === 'PLAIN' && $plain === '') $plain = $dec;
                }
            }
        };
        $walk($struct->parts, '');
        return [$plain, $html];
    }

    private static function decodePartByEncoding(string $data, int $encoding): string {
        return match ($encoding) {
            3 => (string) (base64_decode($data, true) ?: $data),
            4 => quoted_printable_decode($data),
            default => $data,
        };
    }

    private static function decodeMimeText(string $value): string {
        if ($value === '') return '';
        if (function_exists('mb_decode_mimeheader')) {
            return (string) @mb_decode_mimeheader($value);
        }
        if (function_exists('imap_utf8')) {
            return (string) @imap_utf8($value);
        }
        return preg_replace_callback('/=\?([^?]+)\?([BQ])\?([^?]*)\?=/i', static function (array $m): string {
            $enc = strtoupper($m[2]);
            $raw = $enc === 'B' ? base64_decode($m[3], true) : quoted_printable_decode(str_replace('_', ' ', $m[3]));
            return $raw !== false ? $raw : $m[0];
        }, $value) ?? $value;
    }

    private static function parseRawEmail(string $raw): array {
        $norm = str_replace("\r\n", "\n", $raw);
        $split = explode("\n\n", $norm, 2);
        $rawHeaders = $split[0] ?? '';
        $rawBody = $split[1] ?? '';

        $unfolded = preg_replace("/\n[ \t]+/", ' ', $rawHeaders) ?? $rawHeaders;
        $hdrs = [];
        foreach (explode("\n", $unfolded) as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $k = strtolower(trim(substr($line, 0, $pos)));
                $v = trim(substr($line, $pos + 1));
                $hdrs[$k] = $v;
            }
        }

        $plain = '';
        $html = '';
        self::extractMimeParts($hdrs['content-type'] ?? 'text/plain', $hdrs['content-transfer-encoding'] ?? '', $rawBody, $plain, $html);
        return [
            'subject' => self::decodeMimeText((string) ($hdrs['subject'] ?? '')),
            'from' => self::decodeMimeText((string) ($hdrs['from'] ?? '')),
            'to' => self::decodeMimeText((string) ($hdrs['to'] ?? '')),
            'date' => (string) ($hdrs['date'] ?? ''),
            'html' => $html,
            'text' => $plain,
            'message' => $html !== '' ? $html : $plain,
            'headers' => $rawHeaders,
        ];
    }

    private static function extractMimeParts(string $contentType, string $cte, string $body, string &$plain, string &$html): void {
        if (preg_match('/boundary\s*=\s*"?([^";\r\n]+)"?/i', $contentType, $bm)) {
            $boundary = '--' . $bm[1];
            $chunks = explode($boundary, $body);
            foreach ($chunks as $chunk) {
                $chunk = ltrim($chunk, "\r\n");
                if ($chunk === '' || str_starts_with($chunk, '--')) continue;
                $parts = explode("\n\n", str_replace("\r\n", "\n", $chunk), 2);
                if (count($parts) < 2) continue;
                $subHdrs = [];
                foreach (explode("\n", preg_replace("/\n[ \t]+/", ' ', $parts[0]) ?? $parts[0]) as $line) {
                    $p = strpos($line, ':');
                    if ($p !== false) {
                        $subHdrs[strtolower(trim(substr($line, 0, $p)))] = trim(substr($line, $p + 1));
                    }
                }
                self::extractMimeParts(
                    $subHdrs['content-type'] ?? 'text/plain',
                    $subHdrs['content-transfer-encoding'] ?? '',
                    $parts[1],
                    $plain,
                    $html
                );
            }
            return;
        }
        $enc = strtolower(trim($cte));
        $decoded = match ($enc) {
            'base64' => (string) (base64_decode($body, true) ?: $body),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };
        if (preg_match('/charset\s*=\s*"?([^";\s]+)"?/i', $contentType, $cm)) {
            $cs = strtoupper($cm[1]);
            if ($cs !== 'UTF-8' && $cs !== 'US-ASCII' && function_exists('mb_convert_encoding')) {
                $conv = @mb_convert_encoding($decoded, 'UTF-8', $cs);
                if (is_string($conv)) $decoded = $conv;
            }
        }
        if (stripos($contentType, 'text/html') !== false && $html === '') {
            $html = trim($decoded);
        } elseif ($plain === '') {
            $plain = trim($decoded);
        }
    }

    private static function matchesLocalFilter(string $filter, string $subject, string $from, string $body): bool {
        $f = trim($filter);
        if ($f === '' || strtoupper($f) === 'ALL' || strtoupper($f) === 'LATEST') {
            return true;
        }
        if (str_contains($f, ':')) {
            [$k, $v] = explode(':', $f, 2);
            $k = strtolower(trim($k));
            $v = trim($v);
            if ($v === '') return true;
            return match ($k) {
                'from' => stripos($from, $v) !== false,
                'subject' => stripos($subject, $v) !== false,
                'body', 'text' => stripos($subject . ' ' . $from . ' ' . $body, $v) !== false,
                default => true,
            };
        }
        return true;
    }

    private static function consoleDb(): \PDO {
        $root = defined('ROOT_DIR') ? ROOT_DIR : (class_exists('DIR') ? DIR::getRootDir() : dirname(__DIR__));
        $dir = rtrim(str_replace('\\', '/', (string) $root), '/') . '/.mystack';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Unable to create private .mystack storage directory.');
        }
        $pdo = new \PDO('sqlite:' . $dir . '/console.sqlite', null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA synchronous=NORMAL');
        $pdo->exec('CREATE TABLE IF NOT EXISTS phem_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at INTEGER NOT NULL)');
        $pdo->exec('CREATE TABLE IF NOT EXISTS phem_templates (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT UNIQUE NOT NULL, name TEXT NOT NULL, subject TEXT NOT NULL DEFAULT "", preheader TEXT NOT NULL DEFAULT "", html TEXT NOT NULL, blocks_json TEXT NOT NULL DEFAULT "[]", updated_at INTEGER NOT NULL)');
        return $pdo;
    }

    private static function getSavedProfiles(): array {
        $defaults = [
            'smtp' => ['host' => self::$smtpHost ?: '', 'port' => self::$smtpPort ?: 587, 'secure' => self::$smtpSecure ?: 'tls', 'username' => self::$smtpUsername ?: '', 'password' => self::$smtpPassword ?: '', 'from_email' => '', 'from_name' => 'MyStack', 'verify_peer' => true],
            'imap' => ['host' => self::$imapHost ?: '', 'port' => self::$imapPort ?: 993, 'secure' => self::$imapSecure ?: '/ssl', 'folder' => self::$imapFolder ?: 'INBOX', 'username' => self::$imapUsername ?: '', 'password' => self::$imapPassword ?: '', 'verify_peer' => true],
            'pop'  => ['host' => self::$popHost ?: '',  'port' => self::$popPort ?: 995,  'secure' => self::$popSecure ?: '/pop3/ssl', 'folder' => self::$popFolder ?: 'INBOX', 'username' => self::$popUsername ?: '', 'password' => self::$popPassword ?: '', 'verify_peer' => true],
        ];
        try {
            $pdo = self::consoleDb();
            $row = $pdo->query("SELECT value FROM phem_meta WHERE key='profiles'")->fetchColumn();
            if (is_string($row) && $row !== '') {
                $dec = json_decode($row, true);
                if (is_array($dec)) {
                    foreach (['smtp', 'imap', 'pop'] as $sec) {
                        if (!empty($dec[$sec]) && is_array($dec[$sec])) {
                            $defaults[$sec] = array_merge($defaults[$sec], $dec[$sec]);
                            if (!empty($defaults[$sec]['password_enc'])) {
                                $encVal = (string) $defaults[$sec]['password_enc'];
                                if (str_starts_with($encVal, 'phed:') && class_exists('PHED')) {
                                    $encKey = hash('sha256', __FILE__ . '|phem_profile_key');
                                    $decRes = (new PHED())->hide(substr($encVal, 5), $encKey, 'decrypt');
                                    $defaults[$sec]['password'] = !empty($decRes['status']) ? (string) $decRes['data'] : '';
                                } else {
                                    $rawPass = base64_decode($encVal, true);
                                    $defaults[$sec]['password'] = is_string($rawPass) ? $rawPass : '';
                                }
                            }
                            unset($defaults[$sec]['password_enc']);
                        }
                    }
                }
            }
        } catch (\Throwable) {
        }
        return $defaults;
    }

    public static function loadSavedProfile(string $protocol = 'all'): array {
        $p = self::getSavedProfiles();
        if (($protocol === 'all' || $protocol === 'smtp') && !empty($p['smtp']['host'])) {
            self::smtp($p['smtp']['host'], (int) $p['smtp']['port'], (string) $p['smtp']['secure']);
            self::smtpLogin((string) $p['smtp']['username'], (string) $p['smtp']['password']);
        }
        if (($protocol === 'all' || $protocol === 'imap') && !empty($p['imap']['host'])) {
            self::imap($p['imap']['host'], (int) $p['imap']['port'], (string) $p['imap']['secure'], (string) ($p['imap']['folder'] ?? 'INBOX'));
            self::imapLogin((string) $p['imap']['username'], (string) $p['imap']['password']);
        }
        if (($protocol === 'all' || $protocol === 'pop' || $protocol === 'pop3') && !empty($p['pop']['host'])) {
            self::pop($p['pop']['host'], (int) $p['pop']['port'], (string) $p['pop']['secure'], (string) ($p['pop']['folder'] ?? 'INBOX'));
            self::popLogin((string) $p['pop']['username'], (string) $p['pop']['password']);
        }
        return $p;
    }

    public static function saveProfiles(array $input): array {
        $existing = self::getSavedProfiles();
        $store = [];
        foreach (['smtp', 'imap', 'pop'] as $sec) {
            $in = is_array($input[$sec] ?? null) ? $input[$sec] : [];
            $cur = $existing[$sec];
            $merged = array_merge($cur, $in);
            $pw = (string) ($merged['password'] ?? '');
            if ($pw === '' || $pw === '********') {
                $pw = (string) ($cur['password'] ?? '');
            }
            if (isset($in['clear_password']) && !empty($in['clear_password'])) {
                $pw = '';
            }
            $merged['host'] = self::cleanHostName((string) ($merged['host'] ?? ''));
            $merged['port'] = (int) ($merged['port'] ?? 0);
            $merged['verify_peer'] = array_key_exists('verify_peer', $merged) ? filter_var($merged['verify_peer'], FILTER_VALIDATE_BOOLEAN) : true;
            if ($pw !== '' && class_exists('PHED')) {
                $encKey = hash('sha256', __FILE__ . '|phem_profile_key');
                $encRes = (new PHED())->hide($pw, $encKey, 'encrypt');
                $merged['password_enc'] = !empty($encRes['status']) ? ('phed:' . (string) $encRes['data']) : base64_encode($pw);
            } else {
                $merged['password_enc'] = $pw !== '' ? base64_encode($pw) : '';
            }
            unset($merged['password'], $merged['clear_password']);
            $store[$sec] = $merged;
        }
        $pdo = self::consoleDb();
        $stmt = $pdo->prepare('INSERT INTO phem_meta(key, value, updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=excluded.updated_at');
        $stmt->execute(['profiles', json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]);
        return self::loadSavedProfile('all');
    }

    public static function saveTemplate(string $name, string $subject, string $html, string $preheader = '', array $blocks = [], string $slug = ''): array {
        $name = trim($name) ?: 'Untitled Template';
        $slug = $slug !== '' ? (preg_replace('/[^a-z0-9_-]/i', '-', strtolower($slug)) ?: 'tpl') : (preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($name)) ?: ('tpl-' . time()));
        $pdo = self::consoleDb();
        $stmt = $pdo->prepare('INSERT INTO phem_templates(slug, name, subject, preheader, html, blocks_json, updated_at) VALUES(?,?,?,?,?,?,?) ON CONFLICT(slug) DO UPDATE SET name=excluded.name, subject=excluded.subject, preheader=excluded.preheader, html=excluded.html, blocks_json=excluded.blocks_json, updated_at=excluded.updated_at');
        $stmt->execute([$slug, $name, $subject, $preheader, $html, json_encode($blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), time()]);
        return ['ok' => true, 'slug' => $slug, 'name' => $name];
    }

    public static function listTemplates(): array {
        try {
            $pdo = self::consoleDb();
            $rows = $pdo->query('SELECT id, slug, name, subject, preheader, html, blocks_json, updated_at FROM phem_templates ORDER BY updated_at DESC')->fetchAll();
            return is_array($rows) ? $rows : [];
        } catch (\Throwable) {
            return [];
        }
    }

    public static function deleteTemplate(string $slug): bool {
        try {
            $pdo = self::consoleDb();
            $stmt = $pdo->prepare('DELETE FROM phem_templates WHERE slug = ?');
            $stmt->execute([$slug]);
            return $stmt->rowCount() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Queue an SMTP email for asynchronous delivery through the local console queue.
     *
     * Captures the current PHEM::smtp()/PHEM::smtpLogin() configuration and the
     * message into a private .mystack/console.sqlite job row. The existing
     * queue:work worker resolves PHEM_MailQueueHandler, restores the captured
     * configuration and delivers the mail with the queue's built-in retry,
     * backoff and failed-job handling. No queue-system code is modified.
     *
     * Security note: the job payload contains SMTP credentials and message
     * content inside the private .mystack store. Keep its HTTP access guard
     * enabled and treat this state as single-host local data.
     *
     * @param string $from Sender's email address.
     * @param string $name Sender's name.
     * @param string $to Recipient's email address.
     * @param string $cc CC email addresses.
     * @param string $bcc BCC email addresses.
     * @param string $subject Email subject.
     * @param string $message Email message body.
     * @param int $delay Seconds to wait before the job becomes available.
     * @param int $tries Maximum delivery attempts (1-100).
     * @return array status/id/job on success, or status/message on failure.
     */
    public static function queue($from, $name, $to, $cc, $bcc, $subject, $message, $delay = 0, $tries = 3, array $options = []) {
        try {
            if (empty(self::$smtpHost) || (int) self::$smtpPort <= 0) {
                throw new \InvalidArgumentException('Configure PHEM::smtp() before queueing mail.');
            }
            self::assertHeaderSafe((string) $name, 'sender name');
            self::assertHeaderSafe((string) $subject, 'subject');
            $fromEmail = self::validateEmail((string) $from);
            if (array_merge(self::extractEmails($to), self::extractEmails($cc), self::extractEmails($bcc)) === []) {
                throw new \InvalidArgumentException('At least one valid recipient address is required.');
            }
            $root = defined('ROOT_DIR') ? ROOT_DIR : (class_exists('DIR') ? DIR::getRootDir() : '');
            if ((string) $root === '') {
                throw new \RuntimeException('The project root could not be resolved for the queue store.');
            }
            $directory = rtrim(str_replace('\\', '/', (string) $root), '/') . '/.mystack';
            if (!is_dir($directory) && !mkdir($directory, 0775, true) && !is_dir($directory)) {
                throw new \RuntimeException('Unable to create the private .mystack queue directory.');
            }
            $payload = json_encode([
                'host' => (string) self::$smtpHost,
                'port' => (int) self::$smtpPort,
                'secure' => (string) self::$smtpSecure,
                'username' => (string) self::$smtpUsername,
                'password' => (string) self::$smtpPassword,
                'local' => (string) (self::$local ?: self::detectLocalHost()),
                'from' => $fromEmail,
                'name' => (string) $name,
                'to' => $to,
                'cc' => $cc,
                'bcc' => $bcc,
                'subject' => (string) $subject,
                'message' => (string) $message,
                'options' => $options,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $pdo = new \PDO('sqlite:' . $directory . '/console.sqlite', null, null, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=5000; PRAGMA synchronous=NORMAL');
            $pdo->exec('CREATE TABLE IF NOT EXISTS jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job TEXT NOT NULL, payload TEXT NOT NULL, status TEXT NOT NULL DEFAULT "pending", attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3, available_at INTEGER NOT NULL, reserved_at INTEGER, completed_at INTEGER, error TEXT, created_at INTEGER NOT NULL)');
            $statement = $pdo->prepare('INSERT INTO jobs(job,payload,max_attempts,available_at,created_at) VALUES(?,?,?,?,?)');
            $statement->execute([
                'PHEM_MailQueueHandler',
                $payload,
                max(1, min(100, (int) $tries)),
                time() + max(0, (int) $delay),
                time(),
            ]);
            return ['status' => true, 'id' => (int) $pdo->lastInsertId(), 'job' => 'PHEM_MailQueueHandler'];
        } catch (\Throwable $e) {
            return ['status' => false, 'message' => 'Failed to queue email: ' . $e->getMessage()];
        }
    }

    /**
     * Restore a queued SMTP configuration and deliver one email message.
     *
     * Sets the private connection state directly (mirroring PHEM::smtp() and
     * PHEM::smtpLogin()) so console workers never depend on request superglobals.
     *
     * @param array $payload A payload created by PHEM::queue().
     * @return array The smtpSend() status array.
     */
    public static function queueSend(array $payload) {
        $host = self::cleanHostName((string) ($payload['host'] ?? ''));
        $secure = strtolower((string) ($payload['secure'] ?? ''));
        $server = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host;
        self::$smtpHost = $host;
        self::$smtpPort = (int) ($payload['port'] ?? 0);
        self::$smtpSecure = $secure === 'none' ? '' : $secure;
        self::$smtpServer = $server;
        self::$local = (string) ($payload['local'] ?? '') ?: 'localhost';
        self::$smtpUsername = (string) ($payload['username'] ?? '');
        self::$smtpPassword = (string) ($payload['password'] ?? '');
        $opts = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        return self::smtpSend(
            (string) ($payload['from'] ?? ''),
            (string) ($payload['name'] ?? ''),
            $payload['to'] ?? '',
            $payload['cc'] ?? '',
            $payload['bcc'] ?? '',
            (string) ($payload['subject'] ?? ''),
            (string) ($payload['message'] ?? ''),
            $opts
        );
    }
}

/**
 * Console queue handler for PHEM::queue() mail jobs.
 *
 * Resolved by the existing queue:work worker through class_exists(); it restores
 * the queued SMTP configuration, delivers the message and throws on failure so
 * the queue's retry, backoff and failed-job handling applies unchanged.
 */
final class PHEM_MailQueueHandler {
    public static function handle(array $payload): void {
        $result = PHEM::queueSend($payload);
        if (empty($result['status'])) {
            throw new \RuntimeException('PHEM queued mail delivery failed: ' . ($result['message'] ?? 'unknown error'));
        }
    }
}

/**
 * DevTools Mail Studio UI & Handler (`Mail` tab right after `Builder`).
 */
final class PHEM_Studio
{
    public static function studioHandler(array $input = []): array
    {
        $hasDevtoolsSession = !empty($_SESSION['phmo_devtools_unlocked']);
        if (!$hasDevtoolsSession && is_array($_SESSION ?? null)) {
            foreach ($_SESSION as $sKey => $sVal) {
                if (is_string($sKey) && str_starts_with($sKey, 'phmo_devtools_auth_') && !empty($sVal)) {
                    $hasDevtoolsSession = true;
                    break;
                }
            }
        }
        if (class_exists('PHDE', false) && !PHDE::isDebug() && !$hasDevtoolsSession) {
            return ['ok' => false, 'error' => 'Mail Studio requires debug mode or unlocked DevTools.'];
        }
        $action = (string) ($input['action'] ?? 'phem_overview');
        try {
            switch ($action) {
                case 'phem_overview':
                    return self::overviewPayload();

                case 'phem_save_profile':
                    $payload = self::decodeProfileInput($input);
                    PHEM::saveProfiles($payload);
                    return array_merge(['ok' => true, 'message' => 'Mail profiles saved securely in private SQLite storage.'], self::overviewPayload());

                case 'phem_test_connection':
                    $proto = strtolower(trim((string) ($input['protocol'] ?? 'smtp')));
                    $cfg = self::resolveProtocolConfig($proto, $input);
                    $res = PHEM::testConnection($proto, $cfg);
                    return array_merge(['ok' => !empty($res['ok'])], $res);

                case 'phem_send_mail':
                    $smtpCfg = self::resolveProtocolConfig('smtp', $input);
                    $host = trim((string) ($smtpCfg['host'] ?? ''));
                    $port = (int) ($smtpCfg['port'] ?? 0);
                    if ($host === '' || $port <= 0) {
                        return ['ok' => false, 'message' => 'Configure SMTP host and port first.', 'data' => []];
                    }
                    PHEM::smtp($host, $port, (string) ($smtpCfg['secure'] ?? 'tls'));
                    PHEM::smtpLogin((string) ($smtpCfg['username'] ?? ''), (string) ($smtpCfg['password'] ?? ''));

                    $from = trim((string) ($input['from_email'] ?? ($smtpCfg['from_email'] ?? '') ?: ($smtpCfg['username'] ?? '')));
                    $name = trim((string) ($input['from_name'] ?? ($smtpCfg['from_name'] ?? 'MyStack Mail')));
                    $to = trim((string) ($input['to'] ?? ''));
                    $cc = trim((string) ($input['cc'] ?? ''));
                    $bcc = trim((string) ($input['bcc'] ?? ''));
                    $replyTo = trim((string) ($input['reply_to'] ?? ''));
                    $subject = (string) ($input['subject'] ?? 'MyStack Test Email');
                    $body = (string) ($input['body'] ?? '');
                    $varsRaw = trim((string) ($input['vars_json'] ?? ''));
                    if ($varsRaw !== '') {
                        $vars = json_decode($varsRaw, true);
                        if (is_array($vars)) {
                            $body = PHEM::renderTemplate($body, $vars);
                            $subject = PHEM::renderTemplate($subject, $vars, false);
                        }
                    }

                    $attachments = [];
                    if (!empty($input['attachments_json'])) {
                        $attDec = json_decode((string) $input['attachments_json'], true);
                        if (is_array($attDec)) {
                            foreach (array_slice($attDec, 0, 5) as $att) {
                                if (!is_array($att) || empty($att['base64']) || empty($att['name'])) continue;
                                if (strlen((string) $att['base64']) > 3145728) continue;
                                $attachments[] = [
                                    'name' => (string) $att['name'],
                                    'base64' => (string) $att['base64'],
                                    'mime' => (string) ($att['mime'] ?? 'application/octet-stream'),
                                ];
                            }
                        }
                    }

                    $opts = [
                        'verify_peer' => array_key_exists('verify_peer', $smtpCfg) ? (bool) $smtpCfg['verify_peer'] : true,
                        'is_html' => filter_var($input['is_html'] ?? true, FILTER_VALIDATE_BOOLEAN),
                    ];
                    if ($replyTo !== '') $opts['reply_to'] = $replyTo;
                    if ($attachments !== []) $opts['attachments'] = $attachments;

                    $mode = strtolower(trim((string) ($input['send_mode'] ?? 'sync')));
                    if ($mode === 'queue') {
                        $qRes = PHEM::queue($from, $name, $to, $cc, $bcc, $subject, $body, (int) ($input['delay'] ?? 0), 3, $opts);
                        return [
                            'ok' => !empty($qRes['status']),
                            'status' => !empty($qRes['status']),
                            'queued' => true,
                            'id' => $qRes['id'] ?? null,
                            'message' => !empty($qRes['status'])
                                ? ('Email queued into .mystack/console.sqlite (Job #' . ($qRes['id'] ?? '?') . ').')
                                : ($qRes['message'] ?? 'Queue failed'),
                            'data' => ['INFO: Queued for asynchronous delivery via PHEM_MailQueueHandler / PHWK.'],
                        ];
                    }

                    $res = PHEM::smtpSend($from, $name, $to, $cc, $bcc, $subject, $body, $opts);
                    return [
                        'ok' => !empty($res['status']),
                        'status' => !empty($res['status']),
                        'message' => (string) ($res['message'] ?? ''),
                        'duration_ms' => $res['duration_ms'] ?? 0,
                        'data' => is_array($res['data'] ?? null) ? $res['data'] : PHEM::getLog(),
                    ];

                case 'phem_fetch_mail':
                    $proto = strtolower(trim((string) ($input['protocol'] ?? 'imap')));
                    $cfg = self::resolveProtocolConfig($proto === 'pop3' ? 'pop' : $proto, $input);
                    $host = trim((string) ($cfg['host'] ?? ''));
                    $port = (int) ($cfg['port'] ?? 0);
                    if ($host === '' || $port <= 0) {
                        return ['ok' => false, 'error' => strtoupper($proto) . ' host and port are required.', 'messages' => [], 'log' => []];
                    }
                    $filter = trim((string) ($input['filter'] ?? 'ALL'));
                    $query = trim((string) ($input['query'] ?? ''));
                    if ($query !== '' && in_array(strtoupper($filter), ['FROM', 'SUBJECT', 'BODY', 'TEXT', 'TO'], true)) {
                        $filter = strtoupper($filter) . ':' . $query;
                    } elseif ($query !== '' && strtoupper($filter) === 'ALL') {
                        $filter = 'TEXT:' . $query;
                    }
                    $limit = max(1, min(50, (int) ($input['limit'] ?? 20)));
                    $folder = trim((string) ($input['folder'] ?? ($cfg['folder'] ?? 'INBOX'))) ?: 'INBOX';
                    $opts = [
                        'folder' => $folder,
                        'verify_peer' => array_key_exists('verify_peer', $cfg) ? (bool) $cfg['verify_peer'] : true,
                    ];
                    if ($proto === 'pop' || $proto === 'pop3') {
                        PHEM::pop($host, $port, (string) ($cfg['secure'] ?? '/pop3/ssl'), $folder);
                        PHEM::popLogin((string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''));
                        $msgs = PHEM::popGet($filter, $limit, $opts);
                    } else {
                        PHEM::imap($host, $port, (string) ($cfg['secure'] ?? '/ssl'), $folder);
                        PHEM::imapLogin((string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''));
                        $msgs = PHEM::imapGet($filter, $limit, $opts);
                    }
                    return [
                        'ok' => true,
                        'protocol' => $proto,
                        'folder' => $folder,
                        'count' => count($msgs),
                        'messages' => $msgs,
                        'log' => PHEM::getLog(),
                    ];

                case 'phem_spam_check':
                    $subject = (string) ($input['subject'] ?? '');
                    $html = (string) ($input['html'] ?? '');
                    $transactional = filter_var($input['transactional'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    $spamMeta = ['transactional' => $transactional];
                    if (array_key_exists('preheader', $input)) {
                        $spamMeta['preheader'] = (string) $input['preheader'];
                    }
                    return PHEM::analyzeSpam($subject, $html, $spamMeta);

                case 'phem_save_template':
                    $name = (string) ($input['name'] ?? 'Untitled');
                    $slug = (string) ($input['slug'] ?? '');
                    $subject = (string) ($input['subject'] ?? '');
                    $preheader = (string) ($input['preheader'] ?? '');
                    $html = (string) ($input['html'] ?? '');
                    $blocks = json_decode((string) ($input['blocks_json'] ?? '[]'), true);
                    $res = PHEM::saveTemplate($name, $subject, $html, $preheader, is_array($blocks) ? $blocks : [], $slug);
                    return array_merge($res, ['templates' => PHEM::listTemplates()]);

                case 'phem_delete_template':
                    $slug = (string) ($input['slug'] ?? '');
                    $deleted = PHEM::deleteTemplate($slug);
                    return ['ok' => $deleted, 'templates' => PHEM::listTemplates()];

                default:
                    return ['ok' => false, 'error' => 'Unknown Mail Studio action: ' . $action];
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private static function decodeProfileInput(array $input): array
    {
        if (!empty($input['profiles_json'])) {
            $dec = json_decode((string) $input['profiles_json'], true);
            if (is_array($dec)) return $dec;
        }
        return [
            'smtp' => is_array($input['smtp'] ?? null) ? $input['smtp'] : [],
            'imap' => is_array($input['imap'] ?? null) ? $input['imap'] : [],
            'pop' => is_array($input['pop'] ?? null) ? $input['pop'] : [],
        ];
    }

    private static function resolveProtocolConfig(string $proto, array $input): array
    {
        $saved = PHEM::loadSavedProfile('all');
        $key = ($proto === 'pop3') ? 'pop' : (in_array($proto, ['smtp', 'imap', 'pop'], true) ? $proto : 'smtp');
        $cur = $saved[$key] ?? [];
        $override = [];
        if (!empty($input['config_json'])) {
            $dec = json_decode((string) $input['config_json'], true);
            if (is_array($dec)) $override = $dec;
        } elseif (!empty($input['profiles_json'])) {
            $dec = json_decode((string) $input['profiles_json'], true);
            if (is_array($dec) && is_array($dec[$key] ?? null)) $override = $dec[$key];
        }
        $merged = array_merge($cur, $override);
        foreach (['host', 'port', 'secure', 'folder', 'username', 'password', 'from_email', 'from_name', 'verify_peer'] as $field) {
            $prefKey = $key . '_' . $field;
            if (array_key_exists($prefKey, $input)) {
                $merged[$field] = $input[$prefKey];
            }
        }
        if (($merged['password'] ?? '') === '********' || ($merged['password'] ?? '') === '') {
            $merged['password'] = (string) ($cur['password'] ?? '');
        }
        return $merged;
    }

    private static function overviewPayload(): array
    {
        $p = PHEM::loadSavedProfile('all');
        $masked = [];
        foreach (['smtp', 'imap', 'pop'] as $sec) {
            $item = $p[$sec];
            $hasPw = ((string) ($item['password'] ?? '')) !== '';
            $item['has_password'] = $hasPw;
            $item['password'] = $hasPw ? '********' : '';
            $masked[$sec] = $item;
        }
        return [
            'ok' => true,
            'profiles' => $masked,
            'templates' => PHEM::listTemplates(),
            'capabilities' => [
                'stream_socket_client' => function_exists('stream_socket_client'),
                'openssl' => extension_loaded('openssl'),
                'ext_imap' => function_exists('imap_open'),
                'phwk' => class_exists('PHWK', false),
            ],
        ];
    }

    public static function studioMarkup(string $dataUrl = ''): string
    {
        $ep = htmlspecialchars($dataUrl, ENT_QUOTES, 'UTF-8');
        return <<<HTML
<div id="phem-studio" data-endpoint="{$ep}">
  <div class="phem-head">
    <div>
      <h3>PHEM // Mail Operations &amp; Visual Template Studio</h3>
      <span class="phem-muted">Native SMTP / IMAP / POP3 Sockets · Live Debug Transcript · Drag-and-Drop Email Builder · Spam Checker</span>
    </div>
    <div class="phem-subtabs" role="tablist">
      <button type="button" class="phem-tab active" data-sub="conn" onclick="PHEMStudio.switchTab('conn',this)">Connections &amp; Diagnostics</button>
      <button type="button" class="phem-tab" data-sub="compose" onclick="PHEMStudio.switchTab('compose',this)">Send &amp; Debug Log</button>
      <button type="button" class="phem-tab" data-sub="inbox" onclick="PHEMStudio.switchTab('inbox',this)">Inbox / All Mail</button>
      <button type="button" class="phem-tab" data-sub="builder" onclick="PHEMStudio.switchTab('builder',this)">Template Builder</button>
    </div>
  </div>

  <div id="phem-banner" class="phem-banner">Ready — configure SMTP/IMAP/POP3 or design an email template.</div>
  <div id="phem-caps" class="phem-caps"></div>

  <!-- Sub-pane 1: Connections & Diagnostics -->
  <div id="phem-sub-conn" class="phem-subpane active">
    <div class="phem-preset-bar">
      <span class="phem-lbl-inline">Quick Presets:</span>
      <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.applyProviderPreset('gmail')">Gmail</button>
      <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.applyProviderPreset('outlook')">Outlook / M365</button>
      <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.applyProviderPreset('cpanel')">cPanel / Shared Host</button>
      <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.applyProviderPreset('zoho')">Zoho Mail</button>
      <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.applyProviderPreset('mailgun')">Mailgun</button>
      <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.applyProviderPreset('mailpit')">Local Mailpit (:1025)</button>
      <button type="button" class="phem-btn phem-btn-primary phem-ml-auto" onclick="PHEMStudio.saveProfiles()">&#128190; Save All Profiles</button>
    </div>

    <div class="phem-grid-3">
      <div class="phem-card">
        <div class="phem-card-hd"><h4>SMTP (Outgoing)</h4><button type="button" class="phem-btn phem-btn-sm phem-btn-accent" onclick="PHEMStudio.testConn('smtp')">&#9889; Check SMTP</button></div>
        <div class="phem-stack">
          <div class="phem-row-2">
            <label class="phem-lbl">SMTP Host<input type="text" id="phem-smtp-host" placeholder="smtp.example.com"></label>
            <label class="phem-lbl">Port<input type="number" id="phem-smtp-port" value="587"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Security
              <select id="phem-smtp-secure">
                <option value="tls">STARTTLS (587)</option>
                <option value="ssl">SSL/TLS (465)</option>
                <option value="none">Plain TCP (25 / 1025)</option>
              </select>
            </label>
            <label class="phem-chk phem-chk-box"><input type="checkbox" id="phem-smtp-verify" checked><span>Verify TLS Cert</span></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Username<input type="text" id="phem-smtp-user" placeholder="noreply@domain.com"></label>
            <label class="phem-lbl">Password / App Key
              <div class="phem-inline"><input type="password" id="phem-smtp-pass" placeholder="App password"><button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.togglePw('phem-smtp-pass')">&#128065;</button></div>
            </label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Default From Email<input type="email" id="phem-smtp-from" placeholder="noreply@domain.com"></label>
            <label class="phem-lbl">Default From Name<input type="text" id="phem-smtp-fromname" value="MyStack"></label>
          </div>
        </div>
      </div>

      <div class="phem-card">
        <div class="phem-card-hd"><h4>IMAP (Inbox &amp; Folders)</h4><button type="button" class="phem-btn phem-btn-sm phem-btn-accent" onclick="PHEMStudio.testConn('imap')">&#9889; Check IMAP</button></div>
        <div class="phem-stack">
          <div class="phem-row-2">
            <label class="phem-lbl">IMAP Host<input type="text" id="phem-imap-host" placeholder="imap.example.com"></label>
            <label class="phem-lbl">Port<input type="number" id="phem-imap-port" value="993"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Security
              <select id="phem-imap-secure">
                <option value="/ssl">SSL (/ssl :993)</option>
                <option value="/tls">STARTTLS (/tls :143)</option>
                <option value="/notls">Plain (/notls :143)</option>
              </select>
            </label>
            <label class="phem-lbl">Default Folder<input type="text" id="phem-imap-folder" value="INBOX"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Username<input type="text" id="phem-imap-user" placeholder="inbox@domain.com"></label>
            <label class="phem-lbl">Password
              <div class="phem-inline"><input type="password" id="phem-imap-pass" placeholder="Password"><button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.togglePw('phem-imap-pass')">&#128065;</button></div>
            </label>
          </div>
          <label class="phem-chk"><input type="checkbox" id="phem-imap-verify" checked><span>Verify IMAP TLS Certificate</span></label>
        </div>
      </div>

      <div class="phem-card">
        <div class="phem-card-hd"><h4>POP3 (Legacy Fetch)</h4><button type="button" class="phem-btn phem-btn-sm phem-btn-accent" onclick="PHEMStudio.testConn('pop3')">&#9889; Check POP3</button></div>
        <div class="phem-stack">
          <div class="phem-row-2">
            <label class="phem-lbl">POP3 Host<input type="text" id="phem-pop-host" placeholder="pop.example.com"></label>
            <label class="phem-lbl">Port<input type="number" id="phem-pop-port" value="995"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Security
              <select id="phem-pop-secure">
                <option value="/pop3/ssl">SSL (/pop3/ssl :995)</option>
                <option value="/pop3/tls">STLS (/pop3/tls :110)</option>
                <option value="/pop3/notls">Plain (/pop3/notls :110)</option>
              </select>
            </label>
            <label class="phem-chk phem-chk-box"><input type="checkbox" id="phem-pop-verify" checked><span>Verify TLS Cert</span></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Username<input type="text" id="phem-pop-user" placeholder="inbox@domain.com"></label>
            <label class="phem-lbl">Password
              <div class="phem-inline"><input type="password" id="phem-pop-pass" placeholder="Password"><button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.togglePw('phem-pop-pass')">&#128065;</button></div>
            </label>
          </div>
          <span class="phem-muted">Note: Works natively via PHP sockets even if ext-imap is not installed.</span>
        </div>
      </div>
    </div>

    <div class="phem-card">
      <div class="phem-card-hd"><h4>Connection Check Steps &amp; Live Handshake Debug</h4><span id="phem-conn-status" class="phem-pill">Idle</span></div>
      <div id="phem-conn-steps" class="phem-steps"></div>
      <pre id="phem-conn-log" class="phem-console">Click "Check SMTP", "Check IMAP", or "Check POP3" to run live socket diagnostics...</pre>
    </div>
  </div>

  <!-- Sub-pane 2: Send Test Email & Full Debug Text View -->
  <div id="phem-sub-compose" class="phem-subpane">
    <div class="phem-grid-2">
      <div class="phem-card">
        <div class="phem-card-hd"><h4>Compose &amp; Send Email</h4><button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.switchTab('builder',document.querySelector('[data-sub=builder]'))">Open Template Builder</button></div>
        <div class="phem-stack">
          <div class="phem-row-2">
            <label class="phem-lbl">From Email<input type="email" id="phem-send-from" placeholder="noreply@domain.com"></label>
            <label class="phem-lbl">From Name<input type="text" id="phem-send-name" value="MyStack"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">To (comma separated)<input type="text" id="phem-send-to" placeholder="user@example.com"></label>
            <label class="phem-lbl">Reply-To (optional)<input type="email" id="phem-send-replyto" placeholder="support@domain.com"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">CC (optional)<input type="text" id="phem-send-cc" placeholder="cc@example.com"></label>
            <label class="phem-lbl">BCC (optional)<input type="text" id="phem-send-bcc" placeholder="bcc@example.com"></label>
          </div>
          <div class="phem-row-2">
            <label class="phem-lbl">Subject<input type="text" id="phem-send-subject" value="MyStack SMTP Verification Test"></label>
            <label class="phem-lbl">Send Mode
              <select id="phem-send-mode">
                <option value="sync">Immediate SMTP (Full Debug Log)</option>
                <option value="queue">Background Queue (PHEM::queue / PHWK)</option>
              </select>
            </label>
          </div>
          <div class="phem-row-2">
            <label class="phem-chk"><input type="checkbox" id="phem-send-html" checked><span>Send as HTML (multipart/alternative)</span></label>
            <label class="phem-lbl">Attachment (optional)<input type="file" id="phem-send-file" onchange="PHEMStudio.readAttachment(this)"><small id="phem-att-info" class="phem-muted"></small></label>
          </div>
          <label class="phem-lbl">Message Body (HTML or Plain Text)<textarea id="phem-send-body" rows="8">&lt;h2&gt;Hello from MyStack PHEM!&lt;/h2&gt;&lt;p&gt;This verification email confirms your SMTP server, TLS handshake, and MIME formatting are working properly.&lt;/p&gt;</textarea></label>
          <div class="phem-row-actions">
            <button type="button" class="phem-btn phem-btn-primary" id="phem-send-btn" onclick="PHEMStudio.sendMail()">&#9993; Send Email Now</button>
            <button type="button" class="phem-btn" onclick="PHEMStudio.clearCompose()">Clear Fields</button>
          </div>
        </div>
      </div>

      <div class="phem-card phem-flex-col">
        <div class="phem-card-hd">
          <h4>Full SMTP Sending Debug Text View</h4>
          <div class="phem-inline">
            <span id="phem-send-badge" class="phem-pill">Waiting</span>
            <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.copyConsole('phem-send-log')">Copy Debug</button>
            <button type="button" class="phem-btn phem-btn-sm" onclick="document.getElementById('phem-send-log').textContent=''">Clear</button>
          </div>
        </div>
        <pre id="phem-send-log" class="phem-console phem-console-tall">Full socket transcript (`INFO:`, `C:`, `S:`, `[TLS]`, latency, and SMTP server codes) will appear here after sending...</pre>
      </div>
    </div>
  </div>

  <!-- Sub-pane 3: Inbox & All Mail Viewer -->
  <div id="phem-sub-inbox" class="phem-subpane">
    <div class="phem-card">
      <div class="phem-inbox-toolbar">
        <select id="phem-in-proto"><option value="imap">IMAP</option><option value="pop3">POP3</option></select>
        <input type="text" id="phem-in-folder" value="INBOX" placeholder="Folder (INBOX, Sent...)">
        <select id="phem-in-filter">
          <option value="ALL">All Mail</option>
          <option value="UNSEEN">Unread Only</option>
          <option value="SEEN">Read Only</option>
          <option value="FLAGGED">Starred / Flagged</option>
          <option value="FROM">From Contains...</option>
          <option value="SUBJECT">Subject Contains...</option>
          <option value="TEXT">Any Text Contains...</option>
        </select>
        <input type="search" id="phem-in-query" placeholder="Search keyword...">
        <select id="phem-in-limit"><option value="10">10</option><option value="20" selected>20</option><option value="50">50</option></select>
        <button type="button" class="phem-btn phem-btn-primary" onclick="PHEMStudio.fetchInbox()">&#128229; Fetch Mail</button>
        <button type="button" class="phem-btn" onclick="PHEMStudio.toggleInboxLog()">Debug Log</button>
      </div>
      <pre id="phem-inbox-log" class="phem-console" style="display:none;margin-top:8px;max-height:160px"></pre>
    </div>

    <div class="phem-inbox-layout">
      <div class="phem-card phem-inbox-list" id="phem-inbox-list">
        <div class="phem-empty">Click <b>Fetch Mail</b> to inspect messages from your configured IMAP or POP3 mailbox.</div>
      </div>
      <div class="phem-card phem-inbox-reader" id="phem-inbox-reader">
        <div class="phem-reader-hd">
          <div>
            <h4 id="phem-rd-subj">Select a message to read</h4>
            <div id="phem-rd-meta" class="phem-muted"></div>
          </div>
          <div class="phem-inline">
            <button type="button" class="phem-btn phem-btn-sm active" onclick="PHEMStudio.setReaderMode('html',this)">HTML View</button>
            <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.setReaderMode('text',this)">Plain Text</button>
            <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.setReaderMode('raw',this)">Headers</button>
          </div>
        </div>
        <div id="phem-rd-body-wrap" class="phem-rd-body-wrap">
          <iframe id="phem-rd-frame" class="phem-iframe" sandbox="allow-same-origin" title="Email Body Preview"></iframe>
          <pre id="phem-rd-text" class="phem-console" style="display:none;flex:1"></pre>
        </div>
      </div>
    </div>
  </div>

  <!-- Sub-pane 4: Canva/Photoshop-Grade Visual Email Template Builder + App Preview + Hard Spam Audit -->
  <div id="phem-sub-builder" class="phem-subpane">
    <div class="phem-tpl-topbar">
      <div class="phem-tpl-meta-row">
        <label class="phem-lbl">Template Name<input type="text" id="phem-tpl-name" placeholder="e.g. Welcome Onboarding" value="Welcome Onboarding" oninput="PHEMStudio.renderPreviewOnly()"></label>
        <label class="phem-lbl">Email Subject<input type="text" id="phem-tpl-subj" placeholder="Welcome to {{company}}, {{name}}!" value="Welcome to {{company}}, {{name}}!" oninput="PHEMStudio.renderPreviewOnly()"></label>
        <label class="phem-lbl">Inbox Preheader<input type="text" id="phem-tpl-pre" placeholder="Shown next to subject in inbox..." value="Your account is ready — explore your workspace inside." oninput="PHEMStudio.renderPreviewOnly()"></label>
      </div>
      <div class="phem-tpl-toolbar-row">
        <div class="phem-theme-strip">
          <label class="phem-ctrl-chip" title="Primary brand &amp; button accent"><span>Accent</span><input type="color" id="phem-tpl-accent" value="#0284c7" oninput="PHEMStudio.renderBuilder()"></label>
          <label class="phem-ctrl-chip" title="Email backdrop background"><span>Outer BG</span><input type="color" id="phem-tpl-outerbg" value="#f1f5f9" oninput="PHEMStudio.renderBuilder()"></label>
          <label class="phem-ctrl-chip" title="Email container card background"><span>Card BG</span><input type="color" id="phem-tpl-cardbg" value="#ffffff" oninput="PHEMStudio.renderBuilder()"></label>
          <label class="phem-ctrl-chip"><span>Font</span>
            <select id="phem-tpl-font" onchange="PHEMStudio.renderBuilder()">
              <option value="Arial,Helvetica,sans-serif">Arial / Sans</option>
              <option value="'Segoe UI',Roboto,Arial,sans-serif">Modern Sans</option>
              <option value="Georgia,'Times New Roman',serif">Editorial Serif</option>
              <option value="'Trebuchet MS',Verdana,sans-serif">Trebuchet</option>
              <option value="'Courier New',monospace">Monospace</option>
            </select>
          </label>
          <label class="phem-ctrl-chip"><span>Width</span>
            <select id="phem-tpl-width" onchange="PHEMStudio.renderBuilder()">
              <option value="540">540px</option>
              <option value="600" selected>600px</option>
              <option value="660">660px</option>
              <option value="720">720px</option>
            </select>
          </label>
          <label class="phem-ctrl-chip"><span>Radius</span>
            <select id="phem-tpl-radius" onchange="PHEMStudio.renderBuilder()">
              <option value="0">0px</option>
              <option value="6">6px</option>
              <option value="10" selected>10px</option>
              <option value="16">16px</option>
              <option value="22">22px</option>
            </select>
          </label>
        </div>
        <div class="phem-action-strip">
          <button type="button" class="phem-btn phem-btn-sm phem-btn-primary" onclick="PHEMStudio.saveCurrentTemplate()">&#128190; Save Template</button>
          <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.sendBuilderToCompose()">&#8599; Use in Composer</button>
          <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.copyCompiledHtml()">Copy HTML</button>
          <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.copyPhpSnippet()">Copy PHP Code</button>
        </div>
      </div>
    </div>

    <div class="phem-builder-grid">
      <!-- Left: 75+ Categorized Presets + 55+ Design/List/Table/HTML/Media Elements + Saved Templates -->
      <div class="phem-card phem-builder-left">
        <div class="phem-inline" style="justify-content:space-between;margin-bottom:6px">
          <h4>Ready Email Presets</h4>
          <span id="phem-preset-count" class="phem-pill">76</span>
        </div>
        <div class="phem-stack" style="gap:5px;margin-bottom:6px">
          <select id="phem-preset-cat" onchange="PHEMStudio.filterPresets()" title="Filter presets by industry / category">
            <option value="all">All Web Categories (76)</option>
            <option value="auth">Auth &amp; Security (9)</option>
            <option value="ecom">E-Commerce &amp; Orders (10)</option>
            <option value="saas">SaaS &amp; Developer (10)</option>
            <option value="finance">Billing &amp; Finance (8)</option>
            <option value="support">Support &amp; Status (7)</option>
            <option value="events">Events, Edu &amp; Booking (8)</option>
            <option value="hr">HR, Career &amp; Agency (6)</option>
            <option value="realty">Food, Travel &amp; Real Estate (6)</option>
            <option value="marketing">Marketing &amp; Newsletter (8)</option>
            <option value="system">System &amp; Compliance (4)</option>
          </select>
          <input type="search" id="phem-preset-search" oninput="PHEMStudio.filterPresets()" placeholder="Search presets (otp, invoice, saas, job...)">
        </div>
        <div id="phem-preset-list" class="phem-preset-list"></div>

        <div class="phem-inline" style="justify-content:space-between;margin-top:12px;margin-bottom:5px">
          <h4>Elements <small class="phem-muted">(HTML, List, Table, UI)</small></h4>
          <span id="phem-elem-count" class="phem-pill">56</span>
        </div>
        <div class="phem-stack" style="gap:5px">
          <select id="phem-elem-cat" onchange="PHEMStudio.filterPalette()" title="Filter elements by type">
            <option value="all">All Elements (56)</option>
            <option value="layout">Layout &amp; Navigation</option>
            <option value="text">Text, Lists, FAQ &amp; HTML Tags</option>
            <option value="data">Tables, Pricing &amp; Charts</option>
            <option value="media">Media, Video, Maps &amp; Social</option>
            <option value="action">Buttons, Auth, Commerce &amp; Cards</option>
          </select>
          <input type="search" id="phem-elem-search" oninput="PHEMStudio.filterPalette()" placeholder="Filter elements (list, table, html, qr...)">
        </div>
        <div id="phem-block-palette" class="phem-palette"></div>

        <div id="phem-saved-tpls-wrap" style="margin-top:12px">
          <h4>Saved Templates</h4>
          <div id="phem-saved-tpls" class="phem-saved-list"></div>
        </div>
      </div>

      <!-- Unified Main Workspace: Email Studio (Visual Stage + Inspector + Real Mailbox Preview Side-by-Side) -->
      <div id="phem-studio-main-card" class="phem-card phem-studio-main">
        <div class="phem-card-hd phem-studio-unified-hd">
          <div class="phem-inline">
            <h4>Email Studio</h4>
            <span id="phem-preview-mode-badge" class="phem-pill">Edit · Visual Stage</span>
          </div>
          <div class="phem-inline phem-preview-modes">
            <button type="button" class="phem-btn phem-btn-sm active" id="phem-mode-stage" onclick="PHEMStudio.setCanvasMode('stage')">Visual Stage</button>
            <button type="button" class="phem-btn phem-btn-sm" id="phem-mode-list" onclick="PHEMStudio.setCanvasMode('list')">Block List</button>
            <button type="button" class="phem-btn phem-btn-sm" id="phem-mode-raw" onclick="PHEMStudio.setCanvasMode('raw')">HTML Source</button>
            <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.resetThemeStyles()" title="Reset global theme">Reset Theme</button>
            <span class="phem-tb-sep" aria-hidden="true"></span>
            <button type="button" class="phem-btn phem-btn-sm" data-dev="desktop" onclick="PHEMStudio.setPreviewDevice('desktop',this)">Desktop</button>
            <button type="button" class="phem-btn phem-btn-sm" data-dev="mobile" onclick="PHEMStudio.setPreviewDevice('mobile',this)">Mobile (375px)</button>
            <button type="button" class="phem-btn phem-btn-sm" data-dev="app" onclick="PHEMStudio.setPreviewDevice('app',this)">App View</button>
            <button type="button" class="phem-btn phem-btn-sm" id="phem-mb-dark-btn" onclick="PHEMStudio.toggleMailboxDark()" title="Toggle inbox Light/Dark chrome">&#9789; Inbox Theme</button>
            <button type="button" class="phem-btn phem-btn-sm phem-btn-accent" id="phem-fs-btn" onclick="PHEMStudio.toggleFullscreen()">&#9974; Full Screen</button>
          </div>
        </div>

        <div id="phem-studio-split" class="phem-studio-split view-edit">
          <!-- 1: Full-Width Edit Workspace (Visual Stage / Block List / HTML Source + Inspector) -->
          <div class="phem-studio-editor">
            <div class="phem-vars-bar">
              <small class="phem-muted">Preview Vars:</small>
              <input type="text" id="phem-var-name" value="Sakib" oninput="PHEMStudio.renderBuilder()" title="{{name}}" placeholder="{{name}}">
              <input type="text" id="phem-var-company" value="MyStack" oninput="PHEMStudio.renderBuilder()" title="{{company}}" placeholder="{{company}}">
              <input type="text" id="phem-var-otp" value="482910" oninput="PHEMStudio.renderBuilder()" title="{{otp}}" placeholder="{{otp}}">
              <input type="text" id="phem-var-order" value="#ORD-2026" oninput="PHEMStudio.renderBuilder()" title="{{order_id}}" placeholder="{{order_id}}">
            </div>

            <!-- Interactive Canva-Style Visual Stage -->
            <div id="phem-visual-stage" class="phem-visual-stage"></div>
            <div id="phem-canvas-blocks" class="phem-canvas-blocks" style="display:none"></div>
            <textarea id="phem-raw-html" class="phem-console" style="display:none;min-height:280px" oninput="PHEMStudio.syncFromRawHtml()"></textarea>

            <div id="phem-block-inspector" class="phem-inspector">
              <div class="phem-muted">Select or drag any element on the Visual Stage to resize, move, style, add HTML tags/lists/tables, compress media, or inject Custom CSS.</div>
            </div>
          </div>

          <!-- Integrated Real Mailbox Preview + Full Screen Pane -->
          <div id="phem-preview-card" class="phem-preview-pane">
            <div class="phem-fs-only-bar">
              <div class="phem-inline">
                <strong>Real Mailbox Preview</strong>
                <span class="phem-pill" id="phem-fs-mode-badge">Desktop</span>
              </div>
              <div class="phem-inline phem-preview-modes">
                <button type="button" class="phem-btn phem-btn-sm active" data-dev="desktop" onclick="PHEMStudio.setPreviewDevice('desktop',this)">Desktop</button>
                <button type="button" class="phem-btn phem-btn-sm" data-dev="mobile" onclick="PHEMStudio.setPreviewDevice('mobile',this)">Mobile (375px)</button>
                <button type="button" class="phem-btn phem-btn-sm" data-dev="app" onclick="PHEMStudio.setPreviewDevice('app',this)">App View</button>
                <button type="button" class="phem-btn phem-btn-sm" id="phem-mb-dark-fs-btn" onclick="PHEMStudio.toggleMailboxDark()">&#9789; Inbox Theme</button>
                <button type="button" class="phem-btn phem-btn-sm phem-btn-danger" onclick="PHEMStudio.closeFullscreen()">&times; Exit Full Screen (Esc)</button>
              </div>
            </div>

            <div id="phem-mailbox-shell" class="phem-mailbox-shell">
              <!-- Mobile Status Bar (Mobile 375px only) -->
              <div class="phem-mob-status">
                <span>9:41</span>
                <span class="phem-mob-notch">Mail App</span>
                <span>5G &#128267;</span>
              </div>

              <!-- Authentic Mail App Top Toolbar (App View) -->
              <div class="phem-mailapp-topbar">
                <div class="phem-mailapp-logo"><span class="phem-mailapp-m">M</span><span>MyMail</span></div>
                <div class="phem-mailapp-search">&#128269; Search in mail...</div>
                <div class="phem-mailapp-icons" title="Mail Actions">
                  <span>&#128229;</span><span>&#9888;</span><span>&#128465;</span><span>&#9993;</span><span>&#8942;</span>
                </div>
              </div>

              <div class="phem-mailapp-body">
                <!-- Folder Navigation Rail (App View) -->
                <aside class="phem-mailapp-rail">
                  <div class="phem-mailapp-compose">&#9998; Compose</div>
                  <div class="phem-mailapp-nav active">&#128229; Inbox <span>3</span></div>
                  <div class="phem-mailapp-nav">&#9733; Starred <span>1</span></div>
                  <div class="phem-mailapp-nav">&#128338; Snoozed</div>
                  <div class="phem-mailapp-nav">&#10148; Sent</div>
                  <div class="phem-mailapp-nav">&#128196; Drafts <span>2</span></div>
                  <div class="phem-mailapp-nav">&#9888; Spam</div>
                </aside>

                <!-- Inbox List Split Column (Visible in Full Screen App View) -->
                <div class="phem-mailapp-list">
                  <div class="phem-mailapp-list-hd">Inbox · Primary <span class="phem-muted">1-3 of 3</span></div>
                  <div class="phem-mailapp-row active">
                    <div class="phem-mailapp-rtop"><span class="phem-app-dot"></span><strong id="phem-app-from">MyStack</strong><span>Just now</span></div>
                    <div class="phem-mailapp-rsubj" id="phem-app-subj">Welcome to MyStack, Sakib!</div>
                    <div class="phem-mailapp-rpre" id="phem-app-pre">Your workspace is ready.</div>
                  </div>
                  <div class="phem-mailapp-row">
                    <div class="phem-mailapp-rtop"><strong>Cloud Billing</strong><span>Yesterday</span></div>
                    <div class="phem-mailapp-rsubj">Monthly Invoice #4081 Paid</div>
                    <div class="phem-mailapp-rpre">Thank you for your payment of $29.00.</div>
                  </div>
                  <div class="phem-mailapp-row">
                    <div class="phem-mailapp-rtop"><strong>Security Guard</strong><span>Dec 8</span></div>
                    <div class="phem-mailapp-rsubj">New login verified on Chrome</div>
                    <div class="phem-mailapp-rpre">No action needed if this was you.</div>
                  </div>
                </div>

                <!-- Reading Pane (Desktop, Mobile & App View) -->
                <div class="phem-mailapp-reader">
                  <div class="phem-mailbox-chrome">
                    <div class="phem-mb-subj-row">
                      <span class="phem-mb-subj" id="phem-mb-subj">Welcome to MyStack, Sakib!</span>
                      <span class="phem-mb-tag">Inbox</span>
                    </div>
                    <div class="phem-mb-meta">
                      <span class="phem-mb-avatar" id="phem-mb-avatar">M</span>
                      <div style="min-width:0;flex:1">
                        <div><strong id="phem-mb-from">MyStack</strong> <span class="phem-mb-addr" id="phem-mb-from-addr">&lt;noreply@domain.com&gt;</span></div>
                        <div class="phem-mb-submeta">to me &#9662; · <span id="phem-mb-pre">Your account is ready — explore your workspace inside.</span></div>
                      </div>
                      <div class="phem-mb-actions"><span>Just now</span><span>&#9734;</span><span>&#8617;</span></div>
                    </div>
                  </div>
                  <iframe id="phem-tpl-frame" class="phem-tpl-frame" sandbox="allow-same-origin" title="Real Mailbox Preview"></iframe>
                  <div class="phem-mailapp-replybar">
                    <span class="phem-reply-chip">&#8617; Reply</span>
                    <span class="phem-reply-chip">&#8618; Forward</span>
                  </div>
                </div>
              </div>
            </div>

            <div class="phem-send-tpl-bar">
              <input type="email" id="phem-tpl-test-to" placeholder="Recipient email to test template...">
              <button type="button" class="phem-btn phem-btn-primary" onclick="PHEMStudio.sendTemplateTest()">&#9993; Send Template Test</button>
            </div>
            <pre id="phem-tpl-send-log" class="phem-console" style="display:none;max-height:130px;margin-top:6px"></pre>
          </div>
        </div>
      </div>
    </div>

    <!-- Full-Width Hard Real-Time Spam & Deliverability Check -->
    <div class="phem-card phem-spam-card phem-spam-full">
      <div class="phem-card-hd">
        <div>
          <h4>Hard Real-Time Spam &amp; Deliverability Check</h4>
          <span id="phem-spam-telemetry" class="phem-muted">0 words · 0 imgs · 0 links · 0 KB</span>
        </div>
        <div class="phem-inline">
          <label class="phem-chk" style="margin-right:8px"><input type="checkbox" id="phem-tpl-trans" onchange="PHEMStudio.renderBuilder()"><span>Transactional email (OTP, reset, receipt — unsubscribe optional)</span></label>
          <span id="phem-spam-score" class="phem-pill ok">100 / 100</span>
          <button type="button" class="phem-btn phem-btn-sm phem-btn-accent" id="phem-autofix-all" onclick="PHEMStudio.autoFixAllSafe()" title="Apply safe automatic fixes">&#9889; Auto-Fix</button>
          <button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.runServerSpamCheck()">Server Verify</button>
        </div>
      </div>
      <div id="phem-spam-checks" class="phem-spam-list"></div>
      <small class="phem-muted">Strict live audit checks every change across 100% width with exact issue locations and 1-click fixes (live inbox placement also needs valid domain SPF/DKIM/DMARC).</small>
    </div>
  </div>
</div>
HTML;
    }

    public static function studioCss(): string
    {
        return <<<'CSS'
#pane-mail{max-width:1680px!important;margin:0 auto!important;width:100%!important;color:var(--text)!important}
#phem-studio{display:flex;flex-direction:column;gap:12px}
#phem-studio *{box-sizing:border-box}
#phem-studio .phem-head{display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 14px;background:var(--panel);border:1px solid var(--border);border-radius:10px}
#phem-studio .phem-head h3{margin:0;font-size:1.05rem;color:var(--accent)}
#phem-studio .phem-muted{font-size:12px;color:var(--muted)}
#phem-studio .phem-subtabs{display:flex;gap:6px;flex-wrap:wrap}
#phem-studio .phem-tab{display:inline-flex;align-items:center;justify-content:center;padding:7px 12px;border-radius:8px;border:1px solid var(--border);background:var(--panel2);color:var(--text);font-size:12.5px;font-weight:600;cursor:pointer}
#phem-studio .phem-tab.active{background:var(--accent);color:#04101d;border-color:var(--accent)}
#phem-studio .phem-banner{padding:9px 12px;border-radius:8px;border:1px solid var(--border);background:var(--panel);font-size:12.5px}
#phem-studio .phem-banner.err{border-color:var(--bad);color:#fca5a5}
[data-theme="light"] #phem-studio .phem-banner.err{color:#b91c1c}
#phem-studio .phem-caps{display:flex;gap:8px;flex-wrap:wrap}
#phem-studio .phem-subpane{display:none;flex-direction:column;gap:12px}
#phem-studio .phem-subpane.active{display:flex}
#phem-studio .phem-preset-bar,#phem-studio .phem-inbox-toolbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding:10px 12px;background:var(--panel);border:1px solid var(--border);border-radius:10px}
#phem-studio .phem-tpl-topbar{display:flex;flex-direction:column;gap:10px;padding:12px;background:var(--panel);border:1px solid var(--border);border-radius:10px}
#phem-studio .phem-tpl-meta-row{display:grid;grid-template-columns:minmax(180px,.9fr) minmax(240px,1.25fr) minmax(220px,1.15fr);gap:10px;align-items:end;width:100%}
#phem-studio .phem-tpl-toolbar-row{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;padding-top:8px;border-top:1px solid var(--border)}
#phem-studio .phem-theme-strip{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
#phem-studio .phem-action-strip{display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-left:auto}
#phem-studio .phem-ctrl-chip{display:inline-flex;align-items:center;gap:6px;height:32px;padding:0 8px;border-radius:7px;border:1px solid var(--border);background:var(--bg);font-size:11.5px;color:var(--muted);white-space:nowrap}
#phem-studio .phem-ctrl-chip input[type="color"]{width:24px;height:22px;padding:0;border:0;background:transparent;cursor:pointer;vertical-align:middle}
#phem-studio .phem-ctrl-chip select{width:auto!important;height:26px;padding:0 6px!important;border:0!important;background:transparent!important;color:var(--text);font-size:11.5px;font-weight:600;cursor:pointer}
#phem-studio .phem-grid-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
#phem-studio .phem-grid-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
#phem-studio .phem-card{background:var(--panel);border:1px solid var(--border);border-radius:10px;padding:12px;min-width:0}
#phem-studio .phem-flex-col{display:flex;flex-direction:column}
#phem-studio .phem-card-hd{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:10px}
#phem-studio .phem-card-hd h4,#phem-studio .phem-builder-left h4{margin:0;font-size:.92rem;color:var(--text)}
#phem-studio .phem-stack{display:flex;flex-direction:column;gap:8px}
#phem-studio .phem-row-2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;align-items:end}
#phem-studio .phem-row-3{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:6px;align-items:end}
#phem-studio .phem-row-4{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:6px;align-items:end}
#phem-studio .phem-row-actions{display:flex;gap:8px;flex-wrap:wrap}
#phem-studio .phem-lbl{display:flex;flex-direction:column;gap:4px;font-size:11.5px;font-weight:600;color:var(--muted);min-width:0}
#phem-studio .phem-lbl-inline{display:inline-flex;align-items:center;gap:6px;font-size:12px;color:var(--muted)}
#phem-studio input[type="text"],#phem-studio input[type="email"],#phem-studio input[type="password"],#phem-studio input[type="number"],#phem-studio input[type="search"],#phem-studio input[type="url"],#phem-studio select,#phem-studio textarea{width:100%;min-width:0;padding:7px 9px;border-radius:7px;border:1px solid var(--border);background:var(--bg);color:var(--text);font:inherit;font-size:12.5px}
#phem-studio input[type="range"]{width:100%;accent-color:var(--accent);cursor:pointer}
#phem-studio .phem-inline{display:flex;align-items:center;gap:6px;min-width:0;flex-wrap:wrap}
#phem-studio .phem-ml-auto{margin-left:auto}
#phem-studio .phem-chk{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;color:var(--text);cursor:pointer}
#phem-studio .phem-chk-box{padding:8px 0}
#phem-studio .phem-btn{display:inline-flex;align-items:center;justify-content:center;gap:5px;height:32px;padding:0 11px;border-radius:7px;border:1px solid var(--border);background:var(--panel2);color:var(--text);font-size:12px;font-weight:600;cursor:pointer;white-space:nowrap;line-height:1;margin:0;vertical-align:middle}
#phem-studio .phem-btn:hover{border-color:var(--accent)}
#phem-studio .phem-btn.active{background:var(--accent);color:#04101d;border-color:var(--accent)}
#phem-studio .phem-btn-sm{height:28px;padding:0 9px;font-size:11.5px}
#phem-studio .phem-btn-xs{height:22px;padding:0 6px;font-size:10.5px}
#phem-studio .phem-btn-primary{background:var(--accent);color:#04101d;border-color:var(--accent)}
#phem-studio .phem-btn-accent{background:rgba(16,185,129,.16);color:var(--ok);border-color:rgba(16,185,129,.45)}
#phem-studio .phem-btn-danger{background:rgba(239,68,68,.15);color:#fca5a5;border-color:rgba(239,68,68,.45)}
[data-theme="light"] #phem-studio .phem-btn-danger{color:#b91c1c}
#phem-studio .phem-pill{display:inline-flex;align-items:center;height:24px;padding:0 9px;border-radius:999px;font-size:11px;font-weight:700;border:1px solid var(--border);background:var(--panel2);color:var(--text);white-space:nowrap}
#phem-studio .phem-pill.ok{background:rgba(16,185,129,.16);color:var(--ok);border-color:rgba(16,185,129,.4)}
#phem-studio .phem-pill.warn{background:rgba(245,158,11,.16);color:var(--warn);border-color:rgba(245,158,11,.4)}
#phem-studio .phem-pill.bad{background:rgba(239,68,68,.16);color:#f87171;border-color:rgba(239,68,68,.4)}
#phem-studio .phem-steps{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:8px}
#phem-studio .phem-console{margin:0;padding:10px;border-radius:8px;border:1px solid var(--border);background:#050b16;color:#cbd5e1;font-family:ui-monospace,monospace;font-size:12px;line-height:1.5;overflow:auto;white-space:pre-wrap;word-break:break-word;max-height:260px}
[data-theme="light"] #phem-studio .phem-console{background:#f8fafc;color:#0f172a}
#phem-studio .phem-console-tall{flex:1;min-height:360px;max-height:540px}
#phem-studio .phem-inbox-toolbar select,#phem-studio .phem-inbox-toolbar input{width:auto;flex:1 1 130px}
#phem-studio .phem-inbox-layout{display:grid;grid-template-columns:minmax(260px,360px) minmax(0,1fr);gap:12px;min-height:420px}
#phem-studio .phem-inbox-list{display:flex;flex-direction:column;gap:6px;max-height:580px;overflow-y:auto}
#phem-studio .phem-mail-item{padding:9px 10px;border:1px solid var(--border);border-radius:8px;background:var(--bg);cursor:pointer;display:flex;flex-direction:column;gap:3px}
#phem-studio .phem-mail-item.active,#phem-studio .phem-mail-item:hover{border-color:var(--accent)}
#phem-studio .phem-inbox-reader{display:flex;flex-direction:column;gap:10px;min-height:420px}
#phem-studio .phem-reader-hd{display:flex;align-items:flex-start;justify-content:space-between;gap:10px;flex-wrap:wrap;padding-bottom:8px;border-bottom:1px solid var(--border)}
#phem-studio .phem-reader-hd h4{margin:0 0 4px;font-size:1rem}
#phem-studio .phem-rd-body-wrap{flex:1;display:flex;min-height:320px}
#phem-studio .phem-iframe{width:100%;min-height:340px;flex:1;border:1px solid var(--border);border-radius:8px;background:#ffffff}
#phem-studio .phem-builder-grid{display:grid;grid-template-columns:minmax(225px,260px) minmax(0,1fr);gap:12px;align-items:start}
#phem-studio .phem-preset-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:5px;max-height:240px;overflow-y:auto;padding-right:2px}
#phem-studio .phem-preset-item{display:flex;flex-direction:column;gap:1px;padding:5px 7px;border-radius:7px;border:1px solid var(--border);background:var(--bg);color:var(--text);font-size:11px;font-weight:600;cursor:pointer;text-align:left;line-height:1.25}
#phem-studio .phem-preset-item:hover,#phem-studio .phem-preset-item.active{border-color:var(--accent);background:var(--panel2)}
#phem-studio .phem-preset-item small{font-size:9.5px;font-weight:700;color:var(--accent);text-transform:uppercase;letter-spacing:.03em}
#phem-studio .phem-preset-grid,#phem-studio .phem-palette{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:5px;margin-top:6px}
#phem-studio .phem-palette{max-height:310px;overflow-y:auto;padding-right:2px}
#phem-studio .phem-chip,#phem-studio .phem-pal-item{display:flex;align-items:center;min-height:29px;padding:4px 7px;border-radius:7px;border:1px solid var(--border);background:var(--bg);color:var(--text);font-size:11px;font-weight:600;cursor:pointer;text-align:left}
#phem-studio .phem-pal-item{cursor:grab}
#phem-studio .phem-chip:hover,#phem-studio .phem-pal-item:hover{border-color:var(--accent)}
#phem-studio .phem-saved-list{display:flex;flex-direction:column;gap:5px;margin-top:6px}
#phem-studio .phem-studio-unified-hd{padding-bottom:10px;border-bottom:1px solid var(--border);margin-bottom:12px}
#phem-studio .phem-tb-sep{display:inline-block;width:1px;height:22px;background:var(--border);margin:0 3px;vertical-align:middle}
#phem-studio .phem-studio-split{display:block;width:100%}
#phem-studio .phem-studio-editor,#phem-studio .phem-preview-pane{min-width:0;width:100%;display:flex;flex-direction:column}
#phem-studio .phem-studio-split.view-edit .phem-preview-pane{display:none}
#phem-studio .phem-studio-split.view-preview .phem-studio-editor{display:none}
#phem-studio .phem-vars-bar{display:grid;grid-template-columns:auto repeat(4,minmax(0,1fr));gap:6px;align-items:center;margin-bottom:8px}
/* Canva-style Interactive Visual Stage */
#phem-studio .phem-visual-stage{min-height:320px;max-height:520px;overflow:auto;padding:12px;border:1px solid var(--border);border-radius:9px;background:#e2e8f0;display:flex;flex-direction:column;align-items:stretch}
#phem-studio .phem-stage-sheet{width:100%;max-width:100%;background:#ffffff;border-radius:10px;border:1px solid #cbd5e1;box-shadow:0 8px 24px rgba(15,23,42,.12);overflow:visible;padding:6px;display:flex;flex-direction:column;gap:4px}
#phem-studio .phem-st-node{position:relative;width:100%;max-width:100%;border:2px solid transparent;border-radius:6px;cursor:grab;transition:border-color .12s;margin:0 auto}
#phem-studio .phem-st-node:hover{border-color:rgba(2,132,199,.45)}
#phem-studio .phem-st-node.active{border-color:#0284c7;box-shadow:0 0 0 2px rgba(2,132,199,.18)}
#phem-studio .phem-st-node.dragover{border-top:3px solid #10b981}
#phem-studio .phem-st-tools{display:none;position:absolute;top:-14px;right:6px;z-index:10;background:#0f172a;color:#f8fafc;border-radius:6px;padding:2px 4px;gap:3px;align-items:center;box-shadow:0 4px 12px rgba(0,0,0,.35)}
#phem-studio .phem-st-node.active > .phem-st-tools,#phem-studio .phem-st-node:hover > .phem-st-tools{display:inline-flex}
#phem-studio .phem-st-tools button{border:0;background:transparent;color:#e2e8f0;cursor:pointer;font-size:11px;padding:2px 5px;border-radius:4px;font-weight:700}
#phem-studio .phem-st-tools button:hover{background:#0284c7;color:#fff}
#phem-studio .phem-st-tools .phem-st-tag{font-size:10px;font-family:ui-monospace,monospace;color:#38bdf8;padding:0 4px}
#phem-studio .phem-st-inner{overflow:hidden;border-radius:4px;width:100%}
#phem-studio .phem-st-inner table{width:100%!important;min-width:0!important;max-width:100%!important;border-collapse:collapse}
#phem-studio .phem-st-inner th,#phem-studio .phem-st-inner td{min-width:0!important;border-bottom-width:0}
#phem-studio .phem-resizer-b{display:none;position:absolute;left:50%;bottom:-6px;transform:translateX(-50%);width:36px;height:10px;border-radius:99px;background:#0284c7;border:2px solid #fff;cursor:ns-resize;z-index:11}
#phem-studio .phem-resizer-r{display:none;position:absolute;right:-6px;top:50%;transform:translateY(-50%);width:10px;height:36px;border-radius:99px;background:#0284c7;border:2px solid #fff;cursor:ew-resize;z-index:11}
#phem-studio .phem-st-node.active .phem-resizer-b,#phem-studio .phem-st-node.active .phem-resizer-r{display:block}
#phem-studio .phem-canvas-blocks{display:flex;flex-direction:column;gap:6px;min-height:150px;max-height:270px;overflow-y:auto;padding:8px;border:1px dashed var(--border);border-radius:8px;background:var(--bg)}
#phem-studio .phem-cblock{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:7px 9px;border-radius:7px;border:1px solid var(--border);background:var(--panel);cursor:pointer}
#phem-studio .phem-cblock.active{border-color:var(--accent);box-shadow:0 0 0 1px var(--accent)}
#phem-studio .phem-cblock.dragover{border-top:2px solid var(--accent)}
#phem-studio .phem-inspector{margin-top:10px;padding-top:10px;border-top:1px solid var(--border);display:flex;flex-direction:column;gap:8px}
#phem-studio .phem-ins-tabs{display:flex;align-items:center;justify-content:space-between;gap:6px;flex-wrap:wrap;padding-bottom:6px;border-bottom:1px solid var(--border)}
#phem-studio .phem-ins-chips{display:flex;gap:4px;flex-wrap:wrap;margin-top:4px}
#phem-studio .phem-mini-chip{height:22px;padding:0 7px;border-radius:5px;border:1px solid var(--border);background:var(--panel2);color:var(--text);font-size:10.5px;font-weight:600;cursor:pointer}
#phem-studio .phem-mini-chip:hover{border-color:var(--accent);color:var(--accent)}
#phem-studio .phem-style-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px}
#phem-studio .phem-color-box{display:flex;align-items:center;gap:6px;height:32px;padding:0 8px;border-radius:7px;border:1px solid var(--border);background:var(--bg)}
#phem-studio .phem-color-box input[type="color"]{width:24px;height:22px;padding:0;border:0;background:transparent;cursor:pointer}
#phem-studio .phem-color-box span{font-family:ui-monospace,monospace;font-size:11px;color:var(--muted)}
#phem-studio .phem-upload-box{display:flex;flex-direction:column;gap:6px;padding:8px;border:1px dashed var(--accent);border-radius:8px;background:var(--bg)}
#phem-studio .phem-fs-only-bar{display:none;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin-bottom:10px;padding-bottom:8px;border-bottom:1px solid var(--border);flex:0 0 auto;width:100%;z-index:2}
/* Authentic Mailbox Preview + App View + Full Screen Card */
#phem-preview-card.is-fullscreen{position:fixed!important;inset:0!important;width:100vw!important;height:100vh!important;max-width:none!important;z-index:25000!important;margin:0!important;padding:14px!important;border-radius:0!important;display:flex!important;flex-direction:column!important;background:var(--panel)!important;overflow:hidden!important}
#phem-preview-card.is-fullscreen .phem-fs-only-bar{display:flex!important}
#phem-preview-card.is-fullscreen #phem-mailbox-shell{flex:1!important;min-height:0!important;display:flex!important;flex-direction:column!important}
#phem-preview-card.is-fullscreen #phem-mailbox-shell.is-mobile{max-width:390px!important}
#phem-preview-card.is-fullscreen .phem-mailapp-body{flex:1!important;min-height:0!important}
#phem-preview-card.is-fullscreen .phem-mailapp-reader{flex:1!important;min-height:0!important}
#phem-preview-card.is-fullscreen .phem-tpl-frame{flex:1!important;height:100%!important;min-height:240px!important}
#phem-studio .phem-mailbox-shell{border:1px solid var(--border);border-radius:10px;overflow:hidden;background:#ffffff;color:#0f172a;margin:0 auto;width:100%;display:flex;flex-direction:column;transition:max-width .18s ease}
#phem-studio .phem-mailbox-shell.is-mobile{max-width:375px;border:3px solid #1e293b;border-radius:22px;box-shadow:0 16px 36px rgba(0,0,0,.28)}
#phem-studio .phem-mailbox-shell.is-dark{background:#0b1220;color:#e2e8f0}
.phem-mob-status{display:none;align-items:center;justify-content:space-between;padding:6px 14px;background:#0f172a;color:#f8fafc;font-size:11px;font-weight:700}
.phem-mob-notch{padding:2px 10px;border-radius:99px;background:#1e293b;font-size:10px}
.phem-mailbox-shell.is-mobile .phem-mob-status{display:flex}
.phem-mailapp-topbar{display:none;align-items:center;gap:10px;padding:8px 12px;background:#f1f5f9;border-bottom:1px solid #cbd5e1;color:#0f172a}
.phem-mailbox-shell.is-dark .phem-mailapp-topbar{background:#111a2e;border-bottom-color:#1e293b;color:#e2e8f0}
.phem-mailbox-shell.is-app .phem-mailapp-topbar{display:flex}
.phem-mailapp-logo{display:inline-flex;align-items:center;gap:6px;font-weight:800;font-size:13px}
.phem-mailapp-m{width:24px;height:24px;border-radius:6px;background:linear-gradient(135deg,#0284c7,#10b981);color:#fff;display:inline-flex;align-items:center;justify-content:center;font-weight:900;font-size:12px}
.phem-mailapp-search{flex:1;min-width:0;padding:5px 10px;border-radius:99px;background:#ffffff;border:1px solid #cbd5e1;color:#64748b;font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.phem-mailbox-shell.is-dark .phem-mailapp-search{background:#090f1d;border-color:#334155;color:#94a3b8}
.phem-mailapp-icons{display:inline-flex;gap:10px;font-size:13px;opacity:.75}
.phem-mailapp-body{display:flex;flex:1;min-height:0}
.phem-mailapp-rail{display:none;width:138px;flex:0 0 138px;background:#f8fafc;border-right:1px solid #cbd5e1;padding:10px 8px;flex-direction:column;gap:3px;color:#334155}
.phem-mailbox-shell.is-dark .phem-mailapp-rail{background:#0b1220;border-right-color:#1e293b;color:#cbd5e1}
.phem-mailbox-shell.is-app .phem-mailapp-rail{display:flex}
#phem-preview-card.is-fullscreen .phem-mailbox-shell.is-app .phem-mailapp-rail{width:190px;flex:0 0 190px}
.phem-mailapp-compose{padding:7px 10px;margin-bottom:6px;border-radius:10px;background:#c2e7ff;color:#001d35;font-weight:700;font-size:11.5px;text-align:center}
.phem-mailapp-nav{display:flex;align-items:center;justify-content:space-between;padding:5px 8px;border-radius:99px;font-size:11.5px;font-weight:600}
.phem-mailapp-nav.active{background:#d3e3fd;color:#041e49}
.phem-mailbox-shell.is-dark .phem-mailapp-nav.active{background:#1e293b;color:#38bdf8}
.phem-mailapp-nav span{font-size:10px;font-weight:700}
.phem-mailapp-list{display:none;width:210px;flex:0 0 210px;border-right:1px solid #cbd5e1;background:#ffffff;flex-direction:column;overflow-y:auto}
.phem-mailbox-shell.is-dark .phem-mailapp-list{background:#090f1d;border-right-color:#1e293b;color:#e2e8f0}
#phem-preview-card.is-fullscreen .phem-mailbox-shell.is-app .phem-mailapp-list{display:flex;width:270px;flex:0 0 270px}
.phem-mailapp-list-hd{display:flex;justify-content:space-between;padding:8px 10px;font-size:11px;font-weight:700;border-bottom:1px solid #e2e8f0;color:#475569}
.phem-mailapp-row{padding:9px 10px;border-bottom:1px solid #e2e8f0;cursor:pointer}
.phem-mailapp-row.active{background:#eef6ff;border-left:3px solid #0284c7}
.phem-mailbox-shell.is-dark .phem-mailapp-row.active{background:#172033}
.phem-mailapp-rtop{display:flex;align-items:center;gap:5px;font-size:11.5px}
.phem-mailapp-rtop strong{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.phem-mailapp-rtop span{font-size:10px;color:#64748b}
.phem-mailapp-rsubj{font-size:11.5px;font-weight:600;margin-top:2px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.phem-mailapp-rpre{font-size:11px;color:#64748b;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.phem-app-dot{width:7px;height:7px;border-radius:999px;background:#0284c7;flex:0 0 auto}
.phem-mailapp-reader{flex:1;min-width:0;display:flex;flex-direction:column;background:#ffffff}
.phem-mailbox-shell.is-dark .phem-mailapp-reader{background:#0b1220}
.phem-mailbox-chrome{padding:10px 14px;background:#ffffff;border-bottom:1px solid #e2e8f0;color:#0f172a}
.phem-mailbox-shell.is-dark .phem-mailbox-chrome{background:#0f172a;border-bottom-color:#1e293b;color:#f1f5f9}
.phem-mb-subj-row{display:flex;align-items:center;gap:8px;margin-bottom:8px;flex-wrap:wrap}
.phem-mb-subj{font-weight:700;font-size:15px;word-break:break-word}
.phem-mb-tag{padding:2px 7px;border-radius:4px;background:#e2e8f0;color:#334155;font-size:10.5px;font-weight:700}
.phem-mb-meta{display:flex;align-items:center;gap:9px;font-size:12px}
.phem-mb-addr,.phem-mb-submeta,.phem-mb-actions{color:#64748b;font-size:11px}
.phem-mailbox-shell.is-dark .phem-mb-addr,.phem-mailbox-shell.is-dark .phem-mb-submeta,.phem-mailbox-shell.is-dark .phem-mb-actions{color:#94a3b8}
.phem-mb-actions{display:inline-flex;gap:8px;align-items:center;margin-left:auto;white-space:nowrap}
.phem-mb-avatar{width:32px;height:32px;border-radius:999px;background:#0284c7;color:#fff;font-weight:800;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto}
#phem-studio .phem-tpl-frame{width:100%;height:480px;border:0;background:#ffffff;display:block}
.phem-mailapp-replybar{display:none;gap:8px;padding:8px 14px;border-top:1px solid #e2e8f0;background:#f8fafc}
.phem-mailbox-shell.is-dark .phem-mailapp-replybar{background:#0f172a;border-top-color:#1e293b}
.phem-mailbox-shell.is-app .phem-mailapp-replybar{display:flex}
.phem-reply-chip{padding:5px 14px;border-radius:99px;border:1px solid #cbd5e1;font-size:11.5px;font-weight:600;color:#334155;background:#ffffff}
#phem-studio .phem-send-tpl-bar{display:flex;gap:6px;margin-top:10px;flex-wrap:wrap;align-items:center}
#phem-studio .phem-send-tpl-bar input{flex:1 1 180px}
#phem-studio .phem-spam-full{width:100%}
#phem-studio .phem-spam-list{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px;margin-bottom:8px}
#phem-studio .phem-spam-row{display:flex;align-items:flex-start;justify-content:space-between;gap:8px;font-size:11.5px;padding:8px 10px;border-radius:7px;background:var(--bg);border:1px solid var(--border)}
#phem-studio .phem-spam-row.bad{border-color:rgba(239,68,68,.5)}
#phem-studio .phem-spam-row.warn{border-color:rgba(245,158,11,.45)}
#phem-studio .phem-spam-loc{display:inline-block;padding:1px 6px;border-radius:4px;background:var(--panel2);color:var(--accent);font-family:ui-monospace,monospace;font-size:10.5px;margin-left:5px;cursor:pointer}
#phem-studio .phem-spam-fix{font-size:11px;color:var(--ok);margin-top:3px}
@media (max-width:1260px){
  #phem-studio .phem-builder-grid{grid-template-columns:1fr}
  #phem-studio .phem-grid-3,#phem-studio .phem-tpl-meta-row{grid-template-columns:1fr}
  #phem-studio .phem-tb-sep{display:none}
}
@media (max-width:960px){
  #phem-studio .phem-spam-list{grid-template-columns:1fr}
}
@media (max-width:860px){
  #phem-studio .phem-grid-2,#phem-studio .phem-inbox-layout,#phem-studio .phem-row-2,#phem-studio .phem-row-3,#phem-studio .phem-row-4,#phem-studio .phem-vars-bar,#phem-studio .phem-style-grid{grid-template-columns:1fr}
  .phem-mailapp-rail{display:none!important}
}
CSS;
    }

    public static function studioScript(string $dataUrl = ''): string
    {
        $epJson = json_encode($dataUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $js = <<<'JS'
(function(){
  var EP = __PHEM_EP__;
  var booted = false;
  var attachments = [];
  var inboxMessages = [];
  var selectedMsg = null;
  var readerMode = 'html';
  var blocks = [];
  var activeBlockIdx = 0;
  var inspectorTab = 'content';
  var canvasMode = 'stage';
  var studioPane = 'edit';
  var previewDevice = 'desktop';
  var mailboxDark = false;
  var showRawHtml = false;
  var customRawHtml = '';
  var globalCustomCss = '';
  var dragFromIdx = null;
  var dragPaletteType = null;
  var lastFixActions = [];

  var PALETTE = [
    {type:'header', cat:'layout', label:'Header / Logo'},
    {type:'navbar', cat:'layout', label:'Top Navbar Strip'},
    {type:'breadcrumb', cat:'layout', label:'Step / Breadcrumb'},
    {type:'split', cat:'layout', label:'Image + Text Split'},
    {type:'bento3', cat:'layout', label:'3-Col Bento Cards'},
    {type:'signature', cat:'layout', label:'Author Signature'},
    {type:'addresscard', cat:'layout', label:'Office Contact Box'},
    {type:'unsubbar', cat:'layout', label:'Unsubscribe Bar'},
    {type:'spacer', cat:'layout', label:'Spacer'},
    {type:'divider', cat:'layout', label:'Divider Line'},
    {type:'footer', cat:'layout', label:'Email Footer'},

    {type:'hero', cat:'text', label:'Hero Banner'},
    {type:'heading', cat:'text', label:'Display Heading'},
    {type:'text', cat:'text', label:'Rich Text'},
    {type:'list', cat:'text', label:'Checklist (✔)'},
    {type:'ultags', cat:'text', label:'Bulleted List (<ul>)'},
    {type:'olsteps', cat:'text', label:'Numbered List (<ol>)'},
    {type:'callout', cat:'text', label:'Callout Highlight'},
    {type:'quote', cat:'text', label:'Quote / Review'},
    {type:'faq', cat:'text', label:'FAQ Q&A Block'},
    {type:'codeblock', cat:'text', label:'Code Block (<pre>)'},
    {type:'badges', cat:'text', label:'Tag / Badge Strip'},
    {type:'htmltag', cat:'text', label:'HTML Tag / Embed'},

    {type:'table', cat:'data', label:'Data Table'},
    {type:'invoice', cat:'data', label:'Order Receipt Table'},
    {type:'compare', cat:'data', label:'Comparison Matrix'},
    {type:'kvtable', cat:'data', label:'Key-Value Spec'},
    {type:'stats', cat:'data', label:'3-Col Stats / KPI'},
    {type:'features', cat:'data', label:'2-Col Features'},
    {type:'pricing', cat:'data', label:'Pricing Card'},
    {type:'progress', cat:'data', label:'Progress Goal Bar'},
    {type:'timeline', cat:'data', label:'Vertical Timeline'},
    {type:'statuspill', cat:'data', label:'Service Status Row'},

    {type:'image', cat:'media', label:'Image Banner'},
    {type:'gallery', cat:'media', label:'2-Col Image Gallery'},
    {type:'grid3', cat:'media', label:'3-Col Product Grid'},
    {type:'gifbanner', cat:'media', label:'Animated GIF Box'},
    {type:'video', cat:'media', label:'Video Card'},
    {type:'audio', cat:'media', label:'Audio / Podcast'},
    {type:'filecard', cat:'media', label:'Download Card'},
    {type:'avatarcard', cat:'media', label:'Author Bio Card'},
    {type:'mapcard', cat:'media', label:'Location / Map Card'},
    {type:'appstore', cat:'media', label:'App Store Badges'},
    {type:'social', cat:'media', label:'Social Links Bar'},

    {type:'button', cat:'action', label:'CTA Button'},
    {type:'dualbtn', cat:'action', label:'Dual Buttons'},
    {type:'linkrow', cat:'action', label:'Quick Link Row'},
    {type:'otp', cat:'action', label:'OTP Code Box'},
    {type:'coupon', cat:'action', label:'Promo Coupon'},
    {type:'countdown', cat:'action', label:'Urgency Timer'},
    {type:'notice', cat:'action', label:'Alert / Notice'},
    {type:'product', cat:'action', label:'Featured Product'},
    {type:'cartitem', cat:'action', label:'Cart Item Card'},
    {type:'rating', cat:'action', label:'5-Star Feedback'},
    {type:'ticket', cat:'action', label:'Event Pass / Ticket'},
    {type:'referral', cat:'action', label:'Referral Reward Box'}
  ];

  function paintPreviewFrame(fr, html){
    if (!fr) return;
    try { fr.removeAttribute('srcdoc'); } catch(_) {}
    var wrote = false;
    try {
      var doc = fr.contentDocument || (fr.contentWindow && fr.contentWindow.document);
      if (doc) {
        doc.open();
        doc.write(html);
        doc.close();
        wrote = Boolean(doc.body);
      }
    } catch(_) {}
    if (!wrote) {
      fr.srcdoc = html;
    }
  }

  function esc(v){ return String(v == null ? '' : v).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }
  function val(id){ var e = document.getElementById(id); return e ? e.value : ''; }
  function setVal(id, v){ var e = document.getElementById(id); if (e) e.value = v == null ? '' : v; }
  function banner(msg, err){
    var el = document.getElementById('phem-banner');
    if (!el) return;
    el.textContent = msg;
    el.classList.toggle('err', Boolean(err));
  }
  function post(action, params){
    var b = new URLSearchParams();
    b.set('action', action);
    Object.keys(params || {}).forEach(function(k){
      if (params[k] !== undefined && params[k] !== null) b.set(k, String(params[k]));
    });
    var csrf = document.querySelector('meta[name="csrf-token"]');
    var hdrs = {'Content-Type':'application/x-www-form-urlencoded'};
    if (csrf && csrf.content) hdrs['X-CSRF-Token'] = csrf.content;
    return fetch(EP || window.location.pathname, {method:'POST', headers:hdrs, body:b.toString()}).then(function(r){ return r.json(); });
  }

  function hexLum(hex){
    var h = String(hex || '').replace('#','');
    if (h.length === 3) h = h[0]+h[0]+h[1]+h[1]+h[2]+h[2];
    if (h.length !== 6) return -1;
    var r = parseInt(h.slice(0,2),16)/255, g = parseInt(h.slice(2,4),16)/255, b = parseInt(h.slice(4,6),16)/255;
    if (isNaN(r) || isNaN(g) || isNaN(b)) return -1;
    return 0.2126*r + 0.7152*g + 0.0722*b;
  }

  function blockDefaults(type){
    var b;
    switch (type) {
      case 'header': b = {type:'header', brand:'{{company}}', tagline:'Official Notification', imgUrl:'', imgHref:'https://example.com', imgWidth:'120'}; break;
      case 'hero': b = {type:'hero', title:'Welcome to {{company}}!', subtitle:'Everything you need is ready inside your workspace.', bg:'#0284c7', bg2:'#0f172a', gradOn:false, textColor:'#ffffff', padTop:'28', padBottom:'28', align:'center', fontSize:'24'}; break;
      case 'text': b = {type:'text', heading:'Hi {{name}},', body:'Thank you for joining {{company}}. Use the quick link below to access your dashboard anytime.'}; break;
      case 'list': b = {type:'list', title:'Key Highlights', listType:'check', items:"Fast zero-Composer setup in minutes\nBuilt-in real-time spam & deliverability checker\nResponsive desktop, mobile & mail app rendering"}; break;
      case 'ultags': b = {type:'list', title:'Bullet Summary', listType:'bullet', items:"First bullet point with <b>bold</b> highlight\nSecond bullet item with link support\nThird bullet item ready to customize"}; break;
      case 'olsteps': b = {type:'list', title:'Step-by-Step Guide', listType:'number', items:"Create your workspace account\nVerify your email & domain\nDeploy live in one click"}; break;
      case 'navbar': b = {type:'navbar', brand:'{{company}}', links:"Home | https://example.com\nFeatures | https://example.com/features\nPricing | https://example.com/pricing\nDocs | https://example.com/docs"}; break;
      case 'breadcrumb': b = {type:'breadcrumb', step1:'1. Account', step2:'2. Verification', step3:'3. Complete', activeStep:'2'}; break;
      case 'heading': b = {type:'heading', kicker:'NEW RELEASE', title:'Faster Email Workflows for Every Team', subtitle:'Craft responsive layouts and test inboxes instantly.'}; break;
      case 'callout': b = {type:'callout', tag:'PRO TIP', title:'Boost Open Rates by 35%', body:'Keep subject lines under 58 characters and always include clean preview preheaders.'}; break;
      case 'faq': b = {type:'faq', title:'Frequently Asked Questions', faqs:"How do I cancel anytime? | Visit Billing > Plan and click Cancel in one click.\nIs TLS encryption automatic? | Yes, STARTTLS/SSL runs automatically."}; break;
      case 'codeblock': b = {type:'codeblock', label:'API Curl Example', code:'curl -X POST https://example.com/api/send \\\n  -H "Authorization: Bearer {{otp}}" \\\n  -d "to=user@example.com"'}; break;
      case 'badges': b = {type:'badges', title:'Included Capabilities', tags:'Responsive, Dark Mode, High Deliverability, Native SMTP, Queue Ready'}; break;
      case 'bento3': b = {type:'bento3', c1Title:'Fast Setup', c1Body:'Zero bloat architecture.', c2Title:'Auto Audit', c2Body:'Real-time spam checks.', c3Title:'Global Queue', c3Body:'Async worker ready.'}; break;
      case 'compare': b = {type:'table', caption:'Plan Comparison Matrix', headers:'Capability | Free | Pro | Team', rows:"Monthly Emails | 1,000 | Unlimited | Unlimited\nCustom CSS | Basic | Full | Full\nPriority Queue | — | Included | Dedicated", striped:true}; break;
      case 'kvtable': b = {type:'table', caption:'Account Specification', headers:'Property | Value', rows:"Workspace | {{company}}\nOwner | {{name}}\nReference | {{order_id}}\nRegion | Global Edge", striped:true}; break;
      case 'progress': b = {type:'progress', title:'Onboarding Completion', percent:'75', statusText:'3 of 4 setup milestones done', ctaLabel:'Complete Final Step', url:'https://example.com/onboarding'}; break;
      case 'timeline': b = {type:'timeline', title:'Order & Delivery Timeline', steps:"10:00 AM — Order Confirmed ({{order_id}})\n01:30 PM — Packed & Quality Checked\n05:15 PM — Dispatched to Courier Hub"}; break;
      case 'statuspill': b = {type:'statuspill', badge:'OPERATIONAL', service:'All Mail & Queue Nodes', summary:'99.98% uptime over the past 90 days · Zero active incidents.', url:'https://example.com/status'}; break;
      case 'signature': b = {type:'signature', greeting:'Warm regards,', author:'Sakibur Rahman', role:'Founder & Maintainer · {{company}}', email:'hello@example.com', avatar:''}; break;
      case 'addresscard': b = {type:'addresscard', heading:'Visit or Contact Us', company:'{{company}} HQ', address:'House 12, Road 4, Banani, Dhaka 1213', phone:'+880 1700-000000', email:'support@example.com'}; break;
      case 'unsubbar': b = {type:'unsubbar', note:'You are receiving this email because you subscribed on {{company}}.', prefUrl:'https://example.com/preferences', unsubUrl:'https://example.com/unsubscribe'}; break;
      case 'grid3': b = {type:'grid3', p1Title:'Item One', p1Price:'$19', p1Src:'https://placehold.co/180x130/0284c7/ffffff?text=One', p1Url:'https://example.com/1', p2Title:'Item Two', p2Price:'$29', p2Src:'https://placehold.co/180x130/059669/ffffff?text=Two', p2Url:'https://example.com/2', p3Title:'Item Three', p3Price:'$49', p3Src:'https://placehold.co/180x130/7c3aed/ffffff?text=Three', p3Url:'https://example.com/3'}; break;
      case 'gifbanner': b = {type:'image', src:'https://placehold.co/600x220/4f46e5/ffffff?text=Animated+Showcase', alt:'Interactive announcement visual', imgHref:'https://example.com', imgWidth:'100'}; break;
      case 'avatarcard': b = {type:'avatarcard', name:'Amina Rahman', title:'Product Lead · {{company}}', bio:'Sharing monthly architecture notes, workflow speedups, and new template presets.', src:'https://placehold.co/80x80/0284c7/ffffff?text=AR', profileUrl:'https://example.com/team'}; break;
      case 'mapcard': b = {type:'mapcard', title:'Event Venue / Store Location', address:'Bangabandhu International Conference Center, Dhaka', mapImg:'https://placehold.co/560x180/0f172a/38bdf8?text=Map+Preview+Directions', mapUrl:'https://maps.google.com', btnLabel:'Open Directions'}; break;
      case 'appstore': b = {type:'appstore', heading:'Get the Mobile App', subtitle:'Manage workspace & alerts anywhere on iOS and Android.', iosUrl:'https://apps.apple.com', androidUrl:'https://play.google.com'}; break;
      case 'linkrow': b = {type:'linkrow', links:"Dashboard | https://example.com/app\nHelp Center | https://example.com/help\nChangelog | https://example.com/changelog\nStatus | https://example.com/status"}; break;
      case 'product': b = {type:'product', badge:'BEST SELLER', title:'Pro Developer Bundle', desc:'Includes 80+ email templates, API priority routing, and custom theme presets.', price:'$49.00', oldPrice:'$89.00', src:'https://placehold.co/240x200/0284c7/ffffff?text=Pro+Bundle', btnLabel:'Buy Now', url:'https://example.com/buy'}; break;
      case 'cartitem': b = {type:'cartitem', title:'Cloud Workspace License (1 Year)', sku:'SKU-PRO-2026', qty:'1', price:'$49.00', src:'https://placehold.co/90x90/0284c7/ffffff?text=Cart', url:'https://example.com/cart', btnLabel:'Checkout Now'}; break;
      case 'rating': b = {type:'rating', title:'How did we perform on Order {{order_id}}?', subtitle:'Tap a score below (takes 3 seconds):', baseUrl:'https://example.com/rate'}; break;
      case 'ticket': b = {type:'ticket', event:'{{company}} Summit 2026', holder:'{{name}}', passCode:'PASS-{{otp}}', seat:'VIP Hall A · Row 3', dateText:'Friday, 10:00 AM', url:'https://example.com/ticket'}; break;
      case 'referral': b = {type:'referral', heading:'Give $20, Get $20', body:'Invite your developer friends to {{company}}. Both of you get instant credit once they sign up.', code:'INVITE-{{otp}}', btnLabel:'Share Referral Link', url:'https://example.com/refer'}; break;
      case 'table': b = {type:'table', caption:'Summary Breakdown', headers:'Item | Details | Status', rows:"Workspace Setup | Ready to launch | Active\nTLS Encryption | Automatic STARTTLS | Verified\nQueue Worker | Background delivery | Enabled", striped:true}; break;
      case 'htmltag': b = {type:'htmltag', tagLabel:'Custom HTML Block', html:'<div style="padding:14px;border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;">\n  <h3 style="margin:0 0 6px;color:#0f172a;font-size:15px;">Custom HTML Section</h3>\n  <p style="margin:0;color:#475569;font-size:13px;line-height:1.5;">Use <b>&lt;div&gt;</b>, <b>&lt;h1&gt;</b>, <b>&lt;p&gt;</b>, <b>&lt;ul&gt;</b>, <b>&lt;table&gt;</b>, <b>&lt;code&gt;</b>, or target <code>class</code> via Custom CSS.</p>\n</div>'}; break;
      case 'stats': b = {type:'stats', m1Val:'99.9%', m1Lbl:'Delivery Rate', m2Val:'1.2s', m2Lbl:'Avg Latency', m3Val:'24/7', m3Lbl:'Worker Ready'}; break;
      case 'button': b = {type:'button', label:'Open Dashboard', url:'https://example.com/dashboard', align:'center', btnBg:'', btnColor:'#ffffff', btnRadius:'8', btnFull:false}; break;
      case 'dualbtn': b = {type:'dualbtn', primaryLabel:'Get Started', primaryUrl:'https://example.com/start', secondaryLabel:'Learn More', secondaryUrl:'https://example.com/docs', align:'center'}; break;
      case 'image': b = {type:'image', src:'https://placehold.co/600x220/0284c7/ffffff?text=Hero+Visual+Banner', alt:'Email visual banner', imgHref:'https://example.com', imgWidth:'100'}; break;
      case 'split': b = {type:'split', title:'Built for Speed', body:'Design responsive email layouts and test deliverability live without leaving DevTools.', ctaLabel:'Explore', ctaUrl:'https://example.com', src:'https://placehold.co/260x200/0284c7/ffffff?text=Product', alt:'Feature preview', imgHref:'https://example.com', mediaSide:'left'}; break;
      case 'gallery': b = {type:'gallery', leftTitle:'Starter Kit', leftPrice:'$19', leftSrc:'https://placehold.co/260x160/0284c7/ffffff?text=Item+1', leftUrl:'https://example.com/item1', rightTitle:'Pro Studio', rightPrice:'$49', rightSrc:'https://placehold.co/260x160/059669/ffffff?text=Item+2', rightUrl:'https://example.com/item2'}; break;
      case 'video': b = {type:'video', title:'Watch the 2-Minute Walkthrough', thumb:'https://placehold.co/600x240/0f172a/38bdf8?text=Play+Demo+Video', url:'https://example.com/video', caption:'Click thumbnail to watch video'}; break;
      case 'audio': b = {type:'audio', title:'Episode 14: Fast Cloud Shipping', artist:'MyStack Engineering Podcast', duration:'18:40', thumb:'https://placehold.co/100x100/0284c7/ffffff?text=Audio', url:'https://example.com/podcast'}; break;
      case 'filecard': b = {type:'filecard', title:'Invoice_2026_March.pdf', meta:'PDF Document · 240 KB', btnLabel:'Download File', url:'https://example.com/download'}; break;
      case 'otp': b = {type:'otp', title:'Your Verification Code', code:'{{otp}}', note:'Expires in 10 minutes. Never share this code.'}; break;
      case 'features': b = {type:'features', leftTitle:'Fast Setup', leftBody:'Ready in seconds.', rightTitle:'Secure TLS', rightBody:'Protected end-to-end.'}; break;
      case 'pricing': b = {type:'pricing', plan:'Pro Workspace', price:'$29/mo', badge:'MOST POPULAR', perks:'Unlimited emails · Native sockets · Live audit', btnLabel:'Upgrade Plan', url:'https://example.com/upgrade'}; break;
      case 'invoice': b = {type:'invoice', orderId:'{{order_id}}', item:'Pro Workspace Plan', amount:'$29.00', total:'$29.00'}; break;
      case 'coupon': b = {type:'coupon', code:'SAVE20', note:'Apply at checkout before the offer ends.', url:'https://example.com/checkout'}; break;
      case 'countdown': b = {type:'countdown', title:'Offer Ends Soon', days:'02', hours:'14', mins:'45', url:'https://example.com/offer', ctaLabel:'Claim Before Expiry'}; break;
      case 'notice': b = {type:'notice', tone:'info', text:'Important: Please verify your recovery email address in settings.'}; break;
      case 'quote': b = {type:'quote', quote:'Moving to MyStack cut our deployment time in half with zero external bloat.', author:'Amina Rahman, CTO', src:''}; break;
      case 'social': b = {type:'social', label:'Connect with us:', website:'https://example.com', facebook:'', instagram:'', youtube:'', github:'https://github.com/mystack-framework', xUrl:'https://x.com', whatsapp:''}; break;
      case 'spacer': b = {type:'spacer', pad:'20'}; break;
      case 'divider': b = {type:'divider', borderColor:'#e2e8f0', borderWidth:'1'}; break;
      case 'footer': b = {type:'footer', company:'{{company}}', address:'House 12, Road 4, Dhaka, Bangladesh', unsubUrl:'https://example.com/unsubscribe'}; break;
      default: b = {type:'text', heading:'Section', body:'Edit text here.'};
    }
    return b;
  }

  function applyVars(str){
    var map = {
      name: val('phem-var-name') || 'Sakib',
      company: val('phem-var-company') || 'MyStack',
      otp: val('phem-var-otp') || '482910',
      order_id: val('phem-var-order') || '#ORD-2026',
      action_url: 'https://example.com/action'
    };
    return String(str || '').replace(/\{\{\s*([a-zA-Z0-9_.-]+)\s*\}\}/g, function(m, k){
      return map[k] !== undefined ? (k === 'action_url' ? map[k] : esc(map[k])) : m;
    });
  }

  function allowRichInline(str){
    return esc(str)
      .replace(/&lt;(\/?(?:b|strong|i|em|u|s|strike|small|code|mark|sub|sup|br|span))&gt;/gi, '<$1>')
      .replace(/&lt;span\s+style=&quot;([^&]{1,160})&quot;&gt;([\s\S]*?)&lt;\/span&gt;/gi, function(_, st, lbl){
        var safeSt = st.replace(/[^a-zA-Z0-9:#%.,;\-\s()]/g, '');
        return '<span style="'+safeSt+'">'+lbl+'</span>';
      })
      .replace(/&lt;a\s+href=&quot;(https?:\/\/[^&]+|mailto:[^&]+)&quot;&gt;([\s\S]*?)&lt;\/a&gt;/gi, function(_, href, label){
        return '<a href="'+href+'" style="color:inherit;text-decoration:underline;">'+label+'</a>';
      });
  }

  function sanitizeEmailHtml(raw){
    var s = String(raw || '');
    var blockTags = new RegExp('<\\s*(?:'+'scr'+'ipt|ifr'+'ame|obj'+'ect|emb'+'ed|for'+'m|st'+'yle|sv'+'g|ma'+'th)\\b[\\s\\S]*?<\\/\\s*(?:'+'scr'+'ipt|ifr'+'ame|obj'+'ect|emb'+'ed|for'+'m|st'+'yle|sv'+'g|ma'+'th)\\s*>', 'gi');
    var singleTags = new RegExp('<\\s*\\/?(?:'+'scr'+'ipt|ifr'+'ame|obj'+'ect|emb'+'ed|for'+'m|me'+'ta|li'+'nk|ba'+'se|st'+'yle|sv'+'g|ma'+'th|ht'+'ml|he'+'ad|bo'+'dy)\\b[^>]*>', 'gi');
    s = s.replace(blockTags, '').replace(singleTags, '');
    s = s.replace(/(?:^|[\s\/])on[a-z]+\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '');
    s = s.replace(/\b(href|src|action)\s*=\s*(["'])\s*(?:javascript|vbscript|data:text\/html)[^"']*\2/gi, '$1=$2#$2');
    return s;
  }

  function tdAttrs(b){
    var a = '';
    if (b.cssId) {
      var idClean = String(b.cssId).replace(/[^a-zA-Z0-9_-]/g, '');
      if (idClean) a += ' id="' + idClean + '"';
    }
    if (b.cssClass) {
      var clsClean = String(b.cssClass).replace(/[^a-zA-Z0-9_\-\s]/g, '').trim();
      if (clsClean) a += ' class="' + clsClean + '"';
    }
    return a;
  }

  function buildTdStyle(b, accent, cardBg, defPad, defBg, defAlign){
    var pt = (b.padTop !== undefined && b.padTop !== '') ? Number(b.padTop) : null;
    var pr = (b.padRight !== undefined && b.padRight !== '') ? Number(b.padRight) : null;
    var pb = (b.padBottom !== undefined && b.padBottom !== '') ? Number(b.padBottom) : null;
    var pl = (b.padLeft !== undefined && b.padLeft !== '') ? Number(b.padLeft) : null;
    var padStr = (pt!==null || pr!==null || pb!==null || pl!==null)
      ? ((pt!==null?pt:16)+'px '+(pr!==null?pr:24)+'px '+(pb!==null?pb:16)+'px '+(pl!==null?pl:24)+'px')
      : (b.pad ? (Number(b.pad)+'px 24px') : defPad);
    var bgBase = b.bg || defBg || cardBg || '#ffffff';
    var bgCss = 'background:' + esc(bgBase) + ';';
    if (b.gradOn && b.bg2) {
      bgCss = 'background:' + esc(bgBase) + ';background-image:linear-gradient(' + (Number(b.gradAngle)||135) + 'deg,' + esc(bgBase) + ',' + esc(b.bg2) + ');';
    }
    if (b.bgImg) {
      bgCss += 'background-image:url(' + esc(b.bgImg) + ');background-size:cover;background-position:center;';
    }
    var bw = Number(b.borderWidth) || (b.borderStyle && b.borderStyle !== 'none' ? 1 : 0);
    var safeBorderStyle = /^(solid|dashed|dotted|double|groove|ridge|none)$/i.test(String(b.borderStyle || '')) ? b.borderStyle : 'solid';
    var bdrCss = (bw > 0 && b.borderStyle !== 'none')
      ? ('border:' + bw + 'px ' + safeBorderStyle + ' ' + esc(b.borderColor || '#cbd5e1') + ';')
      : '';
    var radCss = b.radius ? ('border-radius:' + Number(b.radius) + 'px;') : '';
    var shMap = {sm:'0 2px 6px rgba(0,0,0,.08)', md:'0 8px 20px rgba(0,0,0,.14)', glow:'0 0 18px rgba(2,132,199,.32)'};
    var shCss = (b.shadow && shMap[b.shadow]) ? ('box-shadow:' + shMap[b.shadow] + ';') : '';
    var fontCss = b.fontFamily ? ('font-family:' + String(b.fontFamily).replace(/[^a-zA-Z0-9,\s'\-"]/g, '') + ';') : '';
    var lhCss = b.lineHeight ? ('line-height:' + Number(b.lineHeight) + ';') : '';
    var lsCss = b.letterSpacing ? ('letter-spacing:' + Number(b.letterSpacing) + 'px;') : '';
    var ttCss = (b.textTransform && b.textTransform !== 'none') ? ('text-transform:' + esc(b.textTransform) + ';') : '';
    var customCss = b.customCss ? (String(b.customCss).replace(/[\r\n<>]/g, ' ') + ';') : '';
    var align = b.align || defAlign || 'center';
    return 'padding:' + padStr + ';' + bgCss + 'text-align:' + esc(align) + ';' + bdrCss + radCss + shCss + fontCss + lhCss + lsCss + ttCss + customCss;
  }

  function wrapBoxWidth(b, innerHtml){
    var w = Number(b.boxWidth) || 100;
    var mt = Number(b.marginTop) || 0;
    var mb = Number(b.marginBottom) || 0;
    var indent = Number(b.offsetX) || 0;
    if (w >= 100 && mt === 0 && mb === 0 && indent === 0) return innerHtml;
    return '<div style="width:'+Math.max(25,Math.min(100,w))+'%;max-width:100%;margin:'+mt+'px '+(indent?('0 '+mb+'px '+indent+'%'):('auto '+mb+'px auto'))+';">'+innerHtml+'</div>';
  }

  function renderBlockHtml(b, accent, cardBg){
    var tc = b.textColor || (b.type === 'hero' ? '#ffffff' : '#334155');
    var hc = b.headingColor || (b.type === 'hero' ? '#ffffff' : '#0f172a');
    var fs = b.fontSize ? Number(b.fontSize) : 0;
    var fw = b.fontWeight ? ('font-weight:' + Number(b.fontWeight) + ';') : '';
    var td = function(defPad, defBg, defAlign){ return buildTdStyle(b, accent, cardBg, defPad, defBg, defAlign); };
    var wrap = function(h){ return wrapBoxWidth(b, h); };
    var tda = tdAttrs(b);

    switch (b.type) {
      case 'header':
        var logoSrc = b.imgUrl || '';
        var logoImg = logoSrc ? ('<img src="'+esc(logoSrc)+'" alt="'+esc(b.brand||'Logo')+'" style="max-width:'+(Number(b.imgWidth)||130)+'px;height:auto;display:block;margin:0 auto 6px;border-radius:'+(Number(b.imgRadius)||6)+'px;">') : '';
        var logoHtml = logoImg + '<span style="font-size:'+(fs||20)+'px;font-weight:800;color:'+esc(b.headingColor||accent)+';">'+esc(b.brand)+'</span>';
        if (b.imgHref) logoHtml = '<a href="'+esc(b.imgHref)+'" style="text-decoration:none;color:inherit;display:inline-block;">'+logoHtml+'</a>';
        return '<tr><td'+tda+' style="'+td('18px 24px', cardBg, 'center')+'border-bottom:1px solid #e2e8f0;">'+wrap(logoHtml+'<div style="font-size:12px;color:'+esc(b.textColor||'#64748b')+';margin-top:2px;">'+esc(b.tagline)+'</div>')+'</td></tr>';

      case 'hero':
        return '<tr><td'+tda+' style="'+td('28px 24px', accent, 'center')+'color:'+esc(tc)+';">'+wrap('<h1 style="margin:0 0 8px;font-size:'+(fs||24)+'px;'+fw+'line-height:1.25;color:'+esc(hc)+';">'+esc(b.title)+'</h1><p style="margin:0;font-size:14px;opacity:.95;line-height:1.5;color:'+esc(tc)+';">'+allowRichInline(b.subtitle)+'</p>')+'</td></tr>';

      case 'text':
        return '<tr><td'+tda+' style="'+td('20px 24px', cardBg, 'left')+'color:'+esc(tc)+';">'+wrap('<h3 style="margin:0 0 8px;font-size:'+(fs||16)+'px;'+fw+'color:'+esc(hc)+';">'+esc(b.heading)+'</h3><p style="margin:0;font-size:14px;line-height:1.65;color:'+esc(tc)+';">'+allowRichInline(b.body)+'</p>')+'</td></tr>';

      case 'list':
        var listRows = String(b.items || '').split(/\r?\n/).map(function(x){ return x.trim(); }).filter(Boolean);
        var listBody = '';
        if ((b.listType || 'check') === 'check') {
          listBody = '<table role="presentation" width="100%" cellspacing="0" cellpadding="4">' + listRows.map(function(item){
            return '<tr><td width="22" valign="top" style="color:'+esc(accent)+';font-weight:800;font-size:14px;">&#10004;</td><td style="font-size:'+(fs||13.5)+'px;line-height:1.55;color:'+esc(tc)+';">'+allowRichInline(item)+'</td></tr>';
          }).join('') + '</table>';
        } else {
          var lTag = b.listType === 'number' ? 'ol' : 'ul';
          listBody = '<'+lTag+' style="margin:0;padding-left:20px;font-size:'+(fs||13.5)+'px;line-height:1.65;color:'+esc(tc)+';">' + listRows.map(function(item){
            return '<li style="margin-bottom:4px;">'+allowRichInline(item)+'</li>';
          }).join('') + '</'+lTag+'>';
        }
        return '<tr><td'+tda+' style="'+td('16px 24px', cardBg, 'left')+'">'+wrap((b.title?'<h3 style="margin:0 0 8px;font-size:'+(fs?fs+2:15.5)+'px;color:'+esc(hc)+';">'+esc(b.title)+'</h3>':'')+listBody)+'</td></tr>';

      case 'table':
        var ths = String(b.headers || '').split('|').map(function(c){ return c.trim(); });
        var trRows = String(b.rows || '').split(/\r?\n/).map(function(r){ return r.trim(); }).filter(Boolean).map(function(r){
          return r.split('|').map(function(c){ return c.trim(); });
        });
        var tblHtml = (b.caption ? '<div style="font-size:14px;font-weight:700;color:'+esc(hc)+';margin-bottom:8px;">'+esc(b.caption)+'</div>' : '')
          + '<table role="presentation" width="100%" cellspacing="0" cellpadding="8" style="border:1px solid #cbd5e1;border-collapse:collapse;font-size:'+(fs||12.5)+'px;color:'+esc(tc)+';">'
          + (ths.length && ths[0] !== '' ? '<tr style="background:'+esc(accent)+';color:#ffffff;">' + ths.map(function(h){ return '<th align="left" style="padding:8px 10px;border:1px solid rgba(255,255,255,.22);font-weight:700;">'+esc(h)+'</th>'; }).join('') + '</tr>' : '')
          + trRows.map(function(cols, ri){
              var rBg = (b.striped !== false && ri % 2 === 1) ? '#f8fafc' : '#ffffff';
              return '<tr style="background:'+rBg+';">' + cols.map(function(col){ return '<td style="padding:8px 10px;border:1px solid #e2e8f0;">'+allowRichInline(col)+'</td>'; }).join('') + '</tr>';
            }).join('')
          + '</table>';
        return '<tr><td'+tda+' style="'+td('16px 24px', cardBg, 'left')+'">'+wrap(tblHtml)+'</td></tr>';

      case 'stats':
        var sBox = function(v, l){ return '<td width="32%" align="center" style="padding:12px 8px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;"><div style="font-size:20px;font-weight:800;color:'+esc(accent)+';">'+esc(v)+'</div><div style="font-size:11px;color:#64748b;margin-top:2px;">'+esc(l)+'</div></td>'; };
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'center')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'+sBox(b.m1Val,b.m1Lbl)+'<td width="2%"></td>'+sBox(b.m2Val,b.m2Lbl)+'<td width="2%"></td>'+sBox(b.m3Val,b.m3Lbl)+'</tr></table>')+'</td></tr>';

      case 'htmltag':
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap(sanitizeEmailHtml(b.html || ''))+'</td></tr>';

      case 'button':
        var btnBg = b.btnBg || accent, btnFg = b.btnColor || '#ffffff';
        var btnRad = (b.btnRadius !== undefined && b.btnRadius !== '') ? Number(b.btnRadius) : 8;
        var btnDisp = b.btnFull ? 'display:block;width:100%;text-align:center;box-sizing:border-box;' : 'display:inline-block;';
        return '<tr><td style="'+td('12px 24px 20px', cardBg, 'center')+'">'+wrap('<a href="'+esc(b.url)+'" style="'+btnDisp+'padding:12px 24px;border-radius:'+btnRad+'px;background:'+esc(btnBg)+';color:'+esc(btnFg)+';font-weight:700;font-size:'+(fs||14)+'px;text-decoration:none;">'+esc(b.label)+'</a>')+'</td></tr>';

      case 'dualbtn':
        return '<tr><td style="'+td('14px 24px', cardBg, 'center')+'">'+wrap('<a href="'+esc(b.primaryUrl)+'" style="display:inline-block;padding:11px 20px;border-radius:8px;background:'+esc(b.btnBg||accent)+';color:'+esc(b.btnColor||'#ffffff')+';font-weight:700;font-size:13.5px;text-decoration:none;margin:4px;">'+esc(b.primaryLabel)+'</a> <a href="'+esc(b.secondaryUrl)+'" style="display:inline-block;padding:10px 18px;border-radius:8px;border:1px solid '+esc(b.btnBg||accent)+';color:'+esc(b.btnBg||accent)+';font-weight:700;font-size:13.5px;text-decoration:none;margin:4px;">'+esc(b.secondaryLabel)+'</a>')+'</td></tr>';

      case 'image':
        var iw = Number(b.imgWidth) || 100;
        var imgEl = '<img src="'+esc(b.src)+'" alt="'+esc(b.alt||'')+'" style="width:'+Math.min(100,Math.max(15,iw))+'%;max-width:100%;height:auto;border-radius:'+(Number(b.imgRadius)||Number(b.radius)||8)+'px;display:block;margin:0 auto;">';
        if (b.imgHref) imgEl = '<a href="'+esc(b.imgHref)+'" style="display:block;text-decoration:none;">'+imgEl+'</a>';
        return '<tr><td style="'+td('12px 24px', cardBg, 'center')+'">'+wrap(imgEl)+'</td></tr>';

      case 'split':
        var sImg = '<img src="'+esc(b.src)+'" alt="'+esc(b.alt||'Feature')+'" style="width:100%;max-width:240px;height:auto;border-radius:8px;display:block;">';
        if (b.imgHref) sImg = '<a href="'+esc(b.imgHref)+'" style="display:block;text-decoration:none;">'+sImg+'</a>';
        var sTxt = '<h3 style="margin:0 0 6px;font-size:16px;color:'+esc(hc)+';">'+esc(b.title)+'</h3><p style="margin:0 0 10px;font-size:13px;line-height:1.55;color:'+esc(tc)+';">'+allowRichInline(b.body)+'</p>'+(b.ctaLabel?'<a href="'+esc(b.ctaUrl||'#')+'" style="display:inline-block;padding:8px 14px;border-radius:6px;background:'+esc(accent)+';color:#fff;font-size:12px;font-weight:700;text-decoration:none;">'+esc(b.ctaLabel)+'</a>':'');
        var c1 = b.mediaSide === 'right' ? ('<td width="54%" valign="middle" style="padding:6px 12px 6px 0;">'+sTxt+'</td><td width="46%" valign="middle">'+sImg+'</td>') : ('<td width="46%" valign="middle" style="padding:6px 12px 6px 0;">'+sImg+'</td><td width="54%" valign="middle">'+sTxt+'</td>');
        return '<tr><td style="'+td('16px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'+c1+'</tr></table>')+'</td></tr>';

      case 'gallery':
        return '<tr><td style="'+td('14px 24px', cardBg, 'center')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'
          +'<td width="48%" valign="top" style="border:1px solid #e2e8f0;border-radius:8px;padding:10px;background:#f8fafc;text-align:center;"><a href="'+esc(b.leftUrl)+'" style="text-decoration:none;color:inherit;"><img src="'+esc(b.leftSrc)+'" alt="'+esc(b.leftTitle)+'" style="width:100%;height:auto;border-radius:6px;display:block;margin-bottom:8px;"><strong style="font-size:13px;color:'+esc(hc)+';">'+esc(b.leftTitle)+'</strong><div style="font-size:12.5px;font-weight:700;color:'+esc(accent)+';margin-top:3px;">'+esc(b.leftPrice)+'</div></a></td>'
          +'<td width="4%"></td>'
          +'<td width="48%" valign="top" style="border:1px solid #e2e8f0;border-radius:8px;padding:10px;background:#f8fafc;text-align:center;"><a href="'+esc(b.rightUrl)+'" style="text-decoration:none;color:inherit;"><img src="'+esc(b.rightSrc)+'" alt="'+esc(b.rightTitle)+'" style="width:100%;height:auto;border-radius:6px;display:block;margin-bottom:8px;"><strong style="font-size:13px;color:'+esc(hc)+';">'+esc(b.rightTitle)+'</strong><div style="font-size:12.5px;font-weight:700;color:'+esc(accent)+';margin-top:3px;">'+esc(b.rightPrice)+'</div></a></td>'
          +'</tr></table>')+'</td></tr>';

      case 'video':
        return '<tr><td style="'+td('16px 24px', cardBg, 'center')+'">'+wrap('<div style="font-size:14px;font-weight:700;color:'+esc(hc)+';margin-bottom:8px;">'+esc(b.title)+'</div><a href="'+esc(b.url)+'" style="display:block;text-decoration:none;"><img src="'+esc(b.thumb)+'" alt="'+esc(b.title)+'" style="max-width:100%;height:auto;border-radius:8px;display:block;margin:0 auto;border:2px solid '+esc(accent)+';"></a><div style="font-size:12px;color:'+esc(tc)+';margin-top:6px;">&#9654; '+esc(b.caption)+'</div>')+'</td></tr>';

      case 'audio':
        return '<tr><td style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="10" style="border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc;"><tr><td width="76"><img src="'+esc(b.thumb)+'" alt="'+esc(b.title)+'" style="width:68px;height:68px;border-radius:8px;display:block;object-fit:cover;"></td><td valign="middle"><div style="font-size:13.5px;font-weight:700;color:'+esc(hc)+';">'+esc(b.title)+'</div><div style="font-size:12px;color:#64748b;margin:3px 0 6px;">'+esc(b.artist)+' &middot; '+esc(b.duration)+'</div><a href="'+esc(b.url)+'" style="display:inline-block;padding:5px 12px;border-radius:99px;background:'+esc(accent)+';color:#fff;font-size:11.5px;font-weight:700;text-decoration:none;">&#9654; Listen Now</a></td></tr></table>')+'</td></tr>';

      case 'filecard':
        return '<tr><td style="'+td('12px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="12" style="border:1px solid #cbd5e1;border-radius:8px;background:#f8fafc;"><tr><td><strong style="font-size:13px;color:'+esc(hc)+';">&#128206; '+esc(b.title)+'</strong><div style="font-size:11.5px;color:#64748b;margin-top:2px;">'+esc(b.meta)+'</div></td><td align="right"><a href="'+esc(b.url)+'" style="display:inline-block;padding:7px 14px;border-radius:6px;background:'+esc(accent)+';color:#fff;font-size:12px;font-weight:700;text-decoration:none;">'+esc(b.btnLabel||'Download')+'</a></td></tr></table>')+'</td></tr>';

      case 'otp':
        return '<tr><td style="'+td('16px 24px', cardBg, 'center')+'">'+wrap('<div style="border:1px dashed '+esc(b.borderColor||accent)+';border-radius:'+(Number(b.radius)||10)+'px;padding:16px;background:#f8fafc;"><div style="font-size:12px;color:#475569;margin-bottom:6px;">'+esc(b.title)+'</div><div style="font-size:'+(fs||28)+'px;font-weight:800;letter-spacing:6px;color:'+esc(hc)+';font-family:monospace;">'+esc(b.code)+'</div><div style="font-size:12px;color:#64748b;margin-top:6px;">'+esc(b.note)+'</div></div>')+'</td></tr>';

      case 'features':
        return '<tr><td style="'+td('16px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td width="48%" valign="top" style="padding:12px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;"><strong style="color:'+esc(hc)+';font-size:13px;">'+esc(b.leftTitle)+'</strong><p style="margin:4px 0 0;font-size:12px;color:#475569;">'+allowRichInline(b.leftBody)+'</p></td><td width="4%"></td><td width="48%" valign="top" style="padding:12px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;"><strong style="color:'+esc(hc)+';font-size:13px;">'+esc(b.rightTitle)+'</strong><p style="margin:4px 0 0;font-size:12px;color:#475569;">'+allowRichInline(b.rightBody)+'</p></td></tr></table>')+'</td></tr>';

      case 'pricing':
        return '<tr><td style="'+td('16px 24px', cardBg, 'center')+'">'+wrap('<div style="border:2px solid '+esc(accent)+';border-radius:10px;padding:18px;background:#f8fafc;">'+(b.badge?'<span style="display:inline-block;padding:2px 10px;border-radius:99px;background:'+esc(accent)+';color:#fff;font-size:10px;font-weight:800;margin-bottom:8px;">'+esc(b.badge)+'</span>':'')+'<div style="font-size:15px;font-weight:700;color:'+esc(hc)+';">'+esc(b.plan)+'</div><div style="font-size:28px;font-weight:800;color:'+esc(accent)+';margin:6px 0;">'+esc(b.price)+'</div><div style="font-size:12.5px;color:#475569;margin-bottom:14px;">'+esc(b.perks)+'</div><a href="'+esc(b.url)+'" style="display:inline-block;padding:10px 22px;border-radius:8px;background:'+esc(accent)+';color:#fff;font-weight:700;font-size:13px;text-decoration:none;">'+esc(b.btnLabel)+'</a></div>')+'</td></tr>';

      case 'notice':
        var nBg = b.bg || (b.tone==='warn'?'#fffbeb':(b.tone==='ok'?'#ecfdf5':'#eff6ff'));
        var nBd = b.borderColor || (b.tone==='warn'?'#f59e0b':(b.tone==='ok'?'#10b981':accent));
        return '<tr><td style="'+td('10px 24px', cardBg, 'left')+'">'+wrap('<div style="padding:12px 14px;border-left:4px solid '+esc(nBd)+';background:'+esc(nBg)+';color:'+esc(b.textColor||'#1e293b')+';font-size:'+(fs||13)+'px;border-radius:'+(Number(b.radius)||4)+'px;">'+allowRichInline(b.text)+'</div>')+'</td></tr>';

      case 'invoice':
        return '<tr><td style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="8" style="border:1px solid #e2e8f0;border-collapse:collapse;font-size:13px;color:#0f172a;"><tr style="background:#f1f5f9;"><th align="left">Order '+esc(b.orderId)+'</th><th align="right">Amount</th></tr><tr><td style="border-top:1px solid #e2e8f0;">'+esc(b.item)+'</td><td align="right" style="border-top:1px solid #e2e8f0;">'+esc(b.amount)+'</td></tr><tr style="font-weight:700;background:#f8fafc;"><td style="border-top:1px solid #cbd5e1;">Total</td><td align="right" style="border-top:1px solid #cbd5e1;color:'+esc(accent)+';">'+esc(b.total)+'</td></tr></table>')+'</td></tr>';

      case 'coupon':
        return '<tr><td style="'+td('14px 24px', cardBg, 'center')+'">'+wrap('<div style="padding:14px;border-radius:'+(Number(b.radius)||8)+'px;background:#f1f5f9;border:1px solid #cbd5e1;"><a href="'+esc(b.url||'#')+'" style="display:inline-block;padding:6px 14px;border-radius:6px;background:'+esc(b.btnBg||accent)+';color:'+esc(b.btnColor||'#ffffff')+';font-family:monospace;font-weight:800;font-size:'+(fs||15)+'px;text-decoration:none;">'+esc(b.code)+'</a><div style="font-size:12px;color:#475569;margin-top:6px;">'+esc(b.note)+'</div></div>')+'</td></tr>';

      case 'countdown':
        return '<tr><td style="'+td('16px 24px', '#0f172a', 'center')+'color:#ffffff;">'+wrap('<div style="font-size:13px;font-weight:700;letter-spacing:.04em;color:#38bdf8;margin-bottom:8px;">'+esc(b.title)+'</div><div style="margin-bottom:12px;"><span style="display:inline-block;padding:8px 12px;margin:0 4px;border-radius:6px;background:#1e293b;font-family:monospace;font-size:18px;font-weight:800;">'+esc(b.days)+'d</span><span style="display:inline-block;padding:8px 12px;margin:0 4px;border-radius:6px;background:#1e293b;font-family:monospace;font-size:18px;font-weight:800;">'+esc(b.hours)+'h</span><span style="display:inline-block;padding:8px 12px;margin:0 4px;border-radius:6px;background:#1e293b;font-family:monospace;font-size:18px;font-weight:800;">'+esc(b.mins)+'m</span></div><a href="'+esc(b.url)+'" style="display:inline-block;padding:9px 20px;border-radius:7px;background:'+esc(accent)+';color:#fff;font-size:13px;font-weight:700;text-decoration:none;">'+esc(b.ctaLabel)+'</a>')+'</td></tr>';

      case 'quote':
        var av = b.src ? ('<img src="'+esc(b.src)+'" alt="'+esc(b.author)+'" style="width:32px;height:32px;border-radius:999px;vertical-align:middle;margin-right:8px;">') : '';
        return '<tr><td style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<blockquote style="margin:0;padding:12px 16px;border-left:4px solid '+esc(accent)+';background:#f8fafc;color:'+esc(tc)+';font-style:italic;font-size:'+(fs||14)+'px;border-radius:4px;">&ldquo;'+allowRichInline(b.quote)+'&rdquo;<footer style="margin-top:8px;font-style:normal;font-size:12px;font-weight:700;color:'+esc(hc)+';">'+av+esc(b.author)+'</footer></blockquote>')+'</td></tr>';

      case 'social':
        var sItem = function(u, lbl){ return u ? ('<a href="'+esc(u)+'" style="color:'+esc(accent)+';font-weight:700;margin:0 6px;text-decoration:none;">'+lbl+'</a>') : ''; };
        return '<tr><td style="'+td('12px 24px', cardBg, 'center')+'font-size:12.5px;color:'+esc(tc)+';">'+wrap('<span style="margin-right:8px;">'+esc(b.label)+'</span>'+sItem(b.website,'Website')+sItem(b.facebook,'Facebook')+sItem(b.instagram,'Instagram')+sItem(b.youtube,'YouTube')+sItem(b.github,'GitHub')+sItem(b.xUrl,'X')+sItem(b.whatsapp,'WhatsApp'))+'</td></tr>';

      case 'spacer':
        var sh = Math.max(4, Number(b.pad)||Number(b.padTop)||20);
        return '<tr><td style="height:'+sh+'px;line-height:'+sh+'px;background:'+esc(b.bg||cardBg)+';font-size:1px;">&nbsp;</td></tr>';

      case 'divider':
        return '<tr><td style="'+td('8px 24px', cardBg, 'center')+'"><hr style="border:0;border-top:'+(Number(b.borderWidth)||1)+'px '+(b.borderStyle||'solid')+' '+esc(b.borderColor||'#e2e8f0')+';width:'+(Number(b.boxWidth)||100)+'%;margin:0 auto;"></td></tr>';

      case 'footer':
        return '<tr><td style="'+td('18px 24px', '#f8fafc', 'center')+'border-top:1px solid #e2e8f0;font-size:12px;color:'+esc(b.textColor||'#64748b')+';">'+wrap('<div>&copy; '+esc(b.company)+' &middot; '+esc(b.address)+'</div><div style="margin-top:6px;"><a href="'+esc(b.unsubUrl)+'" style="color:#475569;text-decoration:underline;">Unsubscribe</a></div>')+'</td></tr>';

      case 'navbar':
        var nLinks = String(b.links||'').split(/\r?\n/).map(function(x){ return x.trim(); }).filter(Boolean).map(function(r){
          var pr = r.split('|');
          return '<a href="'+esc((pr[1]||'#').trim())+'" style="color:'+esc(hc)+';font-size:12.5px;font-weight:700;text-decoration:none;margin:0 8px;">'+esc((pr[0]||'Link').trim())+'</a>';
        }).join('');
        return '<tr><td'+tda+' style="'+td('12px 24px', '#f8fafc', 'center')+'border-bottom:1px solid #e2e8f0;">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr><td align="left" style="font-weight:800;font-size:15px;color:'+esc(accent)+';">'+esc(b.brand)+'</td><td align="right">'+nLinks+'</td></tr></table>')+'</td></tr>';

      case 'breadcrumb':
        var act = String(b.activeStep||'2');
        var stp = function(n, txt){
          var isOn = act === String(n);
          return '<span style="display:inline-block;padding:4px 10px;margin:2px 4px;border-radius:99px;font-size:11.5px;font-weight:700;background:'+(isOn?esc(accent):'#f1f5f9')+';color:'+(isOn?'#ffffff':'#475569')+';">'+esc(txt)+'</span>';
        };
        return '<tr><td'+tda+' style="'+td('10px 24px', cardBg, 'center')+'">'+wrap(stp(1,b.step1)+' &rarr; '+stp(2,b.step2)+' &rarr; '+stp(3,b.step3))+'</td></tr>';

      case 'heading':
        return '<tr><td'+tda+' style="'+td('18px 24px', cardBg, 'center')+'">'+wrap((b.kicker?'<div style="font-size:11px;font-weight:800;letter-spacing:.08em;color:'+esc(accent)+';margin-bottom:4px;text-transform:uppercase;">'+esc(b.kicker)+'</div>':'')+'<h2 style="margin:0 0 6px;font-size:'+(fs||22)+'px;color:'+esc(hc)+';">'+esc(b.title)+'</h2>'+(b.subtitle?'<p style="margin:0;font-size:13.5px;color:'+esc(tc)+';">'+allowRichInline(b.subtitle)+'</p>':''))+'</td></tr>';

      case 'callout':
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<div style="padding:14px 16px;border-radius:10px;background:#eff6ff;border:1px solid '+esc(accent)+';">'+(b.tag?'<span style="display:inline-block;padding:2px 8px;border-radius:4px;background:'+esc(accent)+';color:#fff;font-size:10px;font-weight:800;margin-bottom:6px;">'+esc(b.tag)+'</span>':'')+'<div style="font-size:15px;font-weight:700;color:'+esc(hc)+';margin-bottom:4px;">'+esc(b.title)+'</div><div style="font-size:13px;line-height:1.55;color:'+esc(tc)+';">'+allowRichInline(b.body)+'</div></div>')+'</td></tr>';

      case 'faq':
        var faqRows = String(b.faqs||'').split(/\r?\n/).map(function(x){ return x.trim(); }).filter(Boolean).map(function(r){
          var pr = r.split('|');
          return '<div style="padding:10px 12px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;margin-bottom:8px;"><div style="font-size:13px;font-weight:700;color:'+esc(hc)+';">Q: '+esc((pr[0]||'').trim())+'</div><div style="font-size:12.5px;color:'+esc(tc)+';margin-top:4px;line-height:1.5;">'+allowRichInline((pr[1]||'').trim())+'</div></div>';
        }).join('');
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<h3 style="margin:0 0 10px;font-size:15px;color:'+esc(hc)+';">'+esc(b.title)+'</h3>'+faqRows)+'</td></tr>';

      case 'codeblock':
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap((b.label?'<div style="font-size:11.5px;font-weight:700;color:'+esc(hc)+';margin-bottom:5px;">'+esc(b.label)+'</div>':'')+'<pre style="margin:0;padding:12px 14px;border-radius:8px;background:#0f172a;color:#38bdf8;font-family:monospace;font-size:12px;line-height:1.5;white-space:pre-wrap;word-break:break-word;">'+esc(b.code)+'</pre>')+'</td></tr>';

      case 'badges':
        var tagHtml = String(b.tags||'').split(',').map(function(t){ return t.trim(); }).filter(Boolean).map(function(t){
          return '<span style="display:inline-block;padding:4px 10px;margin:3px;border-radius:99px;background:#f1f5f9;border:1px solid #cbd5e1;color:'+esc(hc)+';font-size:11.5px;font-weight:700;">'+esc(t)+'</span>';
        }).join('');
        return '<tr><td'+tda+' style="'+td('12px 24px', cardBg, 'center')+'">'+wrap((b.title?'<div style="font-size:12px;color:#64748b;margin-bottom:6px;font-weight:700;">'+esc(b.title)+'</div>':'')+tagHtml)+'</td></tr>';

      case 'bento3':
        var bCard = function(t, d){ return '<td width="32%" valign="top" style="padding:11px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;"><strong style="font-size:13px;color:'+esc(accent)+';">'+esc(t)+'</strong><div style="font-size:12px;color:#475569;margin-top:4px;line-height:1.45;">'+esc(d)+'</div></td>'; };
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'+bCard(b.c1Title,b.c1Body)+'<td width="2%"></td>'+bCard(b.c2Title,b.c2Body)+'<td width="2%"></td>'+bCard(b.c3Title,b.c3Body)+'</tr></table>')+'</td></tr>';

      case 'progress':
        var pct = Math.max(0, Math.min(100, Number(b.percent)||0));
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<div style="padding:14px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc;"><div style="display:flex;justify-content:space-between;font-size:13px;font-weight:700;color:'+esc(hc)+';margin-bottom:6px;"><span>'+esc(b.title)+'</span><span style="color:'+esc(accent)+';">'+pct+'%</span></div><div style="height:10px;border-radius:99px;background:#e2e8f0;overflow:hidden;"><div style="width:'+pct+'%;height:10px;background:'+esc(accent)+';border-radius:99px;"></div></div><div style="font-size:12px;color:#64748b;margin-top:6px;">'+esc(b.statusText)+'</div>'+(b.ctaLabel?'<a href="'+esc(b.url||'#')+'" style="display:inline-block;margin-top:10px;padding:7px 14px;border-radius:6px;background:'+esc(accent)+';color:#fff;font-size:12px;font-weight:700;text-decoration:none;">'+esc(b.ctaLabel)+'</a>':'')+'</div>')+'</td></tr>';

      case 'timeline':
        var tlRows = String(b.steps||'').split(/\r?\n/).map(function(x){ return x.trim(); }).filter(Boolean).map(function(s){
          return '<tr><td width="20" valign="top" style="padding:5px 0;"><span style="display:inline-block;width:10px;height:10px;border-radius:99px;background:'+esc(accent)+';margin-top:4px;"></span></td><td style="padding:4px 0 8px;font-size:13px;color:'+esc(tc)+';border-bottom:1px dashed #e2e8f0;">'+allowRichInline(s)+'</td></tr>';
        }).join('');
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<div style="font-size:14px;font-weight:700;color:'+esc(hc)+';margin-bottom:8px;">'+esc(b.title)+'</div><table role="presentation" width="100%" cellspacing="0" cellpadding="0">'+tlRows+'</table>')+'</td></tr>';

      case 'statuspill':
        return '<tr><td'+tda+' style="'+td('12px 24px', cardBg, 'left')+'">'+wrap('<div style="padding:12px 14px;border:1px solid #10b981;border-radius:8px;background:#ecfdf5;"><span style="display:inline-block;padding:2px 8px;border-radius:99px;background:#10b981;color:#fff;font-size:10.5px;font-weight:800;margin-right:8px;">'+esc(b.badge)+'</span><strong style="font-size:13px;color:#065f46;">'+esc(b.service)+'</strong><div style="font-size:12px;color:#047857;margin-top:4px;">'+esc(b.summary)+(b.url?' <a href="'+esc(b.url)+'" style="color:#065f46;font-weight:700;">View Status &rarr;</a>':'')+'</div></div>')+'</td></tr>';

      case 'signature':
        var sAv = b.avatar ? ('<td width="58" valign="middle"><img src="'+esc(b.avatar)+'" alt="'+esc(b.author)+'" style="width:48px;height:48px;border-radius:999px;object-fit:cover;"></td>') : '';
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<div style="font-size:13px;color:#64748b;margin-bottom:8px;">'+esc(b.greeting)+'</div><table role="presentation" cellspacing="0" cellpadding="0"><tr>'+sAv+'<td valign="middle"><div style="font-size:14px;font-weight:800;color:'+esc(hc)+';">'+esc(b.author)+'</div><div style="font-size:12px;color:#475569;">'+esc(b.role)+'</div><div style="font-size:11.5px;color:'+esc(accent)+';">'+esc(b.email)+'</div></td></tr></table>')+'</td></tr>';

      case 'addresscard':
        return '<tr><td'+tda+' style="'+td('12px 24px', cardBg, 'left')+'">'+wrap('<div style="padding:12px 14px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;font-size:12.5px;color:'+esc(tc)+';"><strong style="font-size:13px;color:'+esc(hc)+';">'+esc(b.heading)+'</strong><div style="margin-top:4px;"><strong>'+esc(b.company)+'</strong> &middot; '+esc(b.address)+'</div><div style="margin-top:3px;color:#64748b;">'+esc(b.phone)+' &middot; '+esc(b.email)+'</div></div>')+'</td></tr>';

      case 'unsubbar':
        return '<tr><td'+tda+' style="'+td('12px 24px', '#f1f5f9', 'center')+'font-size:11.5px;color:#64748b;">'+wrap('<div>'+esc(b.note)+'</div><div style="margin-top:5px;"><a href="'+esc(b.prefUrl)+'" style="color:'+esc(accent)+';margin:0 6px;">Email Preferences</a> &middot; <a href="'+esc(b.unsubUrl)+'" style="color:#475569;margin:0 6px;">Unsubscribe</a></div>')+'</td></tr>';

      case 'grid3':
        var gBox = function(t, pr, s, u){ return '<td width="32%" valign="top" style="padding:8px;border:1px solid #e2e8f0;border-radius:8px;background:#f8fafc;text-align:center;"><a href="'+esc(u)+'" style="text-decoration:none;color:inherit;"><img src="'+esc(s)+'" alt="'+esc(t)+'" style="width:100%;height:auto;border-radius:6px;display:block;margin-bottom:6px;"><div style="font-size:12.5px;font-weight:700;color:'+esc(hc)+';">'+esc(t)+'</div><div style="font-size:12px;font-weight:800;color:'+esc(accent)+';margin-top:2px;">'+esc(pr)+'</div></a></td>'; };
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'center')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="0"><tr>'+gBox(b.p1Title,b.p1Price,b.p1Src,b.p1Url)+'<td width="2%"></td>'+gBox(b.p2Title,b.p2Price,b.p2Src,b.p2Url)+'<td width="2%"></td>'+gBox(b.p3Title,b.p3Price,b.p3Src,b.p3Url)+'</tr></table>')+'</td></tr>';

      case 'avatarcard':
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="10" style="border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc;"><tr><td width="72" valign="top"><img src="'+esc(b.src)+'" alt="'+esc(b.name)+'" style="width:60px;height:60px;border-radius:999px;display:block;object-fit:cover;"></td><td valign="middle"><div style="font-size:14px;font-weight:800;color:'+esc(hc)+';">'+esc(b.name)+'</div><div style="font-size:11.5px;color:'+esc(accent)+';font-weight:600;margin-bottom:4px;">'+esc(b.title)+'</div><div style="font-size:12.5px;color:'+esc(tc)+';line-height:1.45;">'+esc(b.bio)+'</div>'+(b.profileUrl?'<a href="'+esc(b.profileUrl)+'" style="display:inline-block;margin-top:6px;font-size:11.5px;font-weight:700;color:'+esc(accent)+';">View Profile &rarr;</a>':'')+'</td></tr></table>')+'</td></tr>';

      case 'mapcard':
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<div style="border:1px solid #cbd5e1;border-radius:10px;overflow:hidden;background:#f8fafc;"><a href="'+esc(b.mapUrl)+'" style="display:block;"><img src="'+esc(b.mapImg)+'" alt="'+esc(b.title)+'" style="width:100%;height:auto;display:block;"></a><div style="padding:12px 14px;"><strong style="font-size:14px;color:'+esc(hc)+';">'+esc(b.title)+'</strong><div style="font-size:12px;color:#475569;margin:4px 0 8px;">'+esc(b.address)+'</div><a href="'+esc(b.mapUrl)+'" style="display:inline-block;padding:7px 14px;border-radius:6px;background:'+esc(accent)+';color:#fff;font-size:12px;font-weight:700;text-decoration:none;">'+esc(b.btnLabel)+'</a></div></div>')+'</td></tr>';

      case 'appstore':
        return '<tr><td'+tda+' style="'+td('16px 24px', '#0f172a', 'center')+'color:#ffffff;">'+wrap('<div style="font-size:15px;font-weight:800;margin-bottom:4px;">'+esc(b.heading)+'</div><div style="font-size:12px;color:#94a3b8;margin-bottom:12px;">'+esc(b.subtitle)+'</div><a href="'+esc(b.iosUrl)+'" style="display:inline-block;padding:8px 16px;margin:4px;border-radius:8px;background:#ffffff;color:#0f172a;font-size:12px;font-weight:800;text-decoration:none;">Download iOS App</a><a href="'+esc(b.androidUrl)+'" style="display:inline-block;padding:8px 16px;margin:4px;border-radius:8px;background:'+esc(accent)+';color:#ffffff;font-size:12px;font-weight:800;text-decoration:none;">Get on Google Play</a>')+'</td></tr>';

      case 'linkrow':
        var qLinks = String(b.links||'').split(/\r?\n/).map(function(x){ return x.trim(); }).filter(Boolean).map(function(r){
          var pr = r.split('|');
          return '<a href="'+esc((pr[1]||'#').trim())+'" style="color:'+esc(accent)+';font-weight:700;font-size:12.5px;margin:0 10px;text-decoration:none;">'+esc((pr[0]||'Link').trim())+'</a>';
        }).join('&middot;');
        return '<tr><td'+tda+' style="'+td('10px 24px', '#f8fafc', 'center')+'border-top:1px solid #e2e8f0;border-bottom:1px solid #e2e8f0;">'+wrap(qLinks)+'</td></tr>';

      case 'product':
        return '<tr><td'+tda+' style="'+td('14px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="10" style="border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc;"><tr><td width="42%" valign="top"><img src="'+esc(b.src)+'" alt="'+esc(b.title)+'" style="width:100%;height:auto;border-radius:8px;display:block;"></td><td valign="middle">'+(b.badge?'<span style="display:inline-block;padding:2px 8px;border-radius:4px;background:'+esc(accent)+';color:#fff;font-size:10px;font-weight:800;margin-bottom:5px;">'+esc(b.badge)+'</span>':'')+'<div style="font-size:15px;font-weight:800;color:'+esc(hc)+';">'+esc(b.title)+'</div><div style="font-size:12px;color:#475569;margin:4px 0 8px;">'+esc(b.desc)+'</div><div style="margin-bottom:10px;"><strong style="font-size:18px;color:'+esc(accent)+';">'+esc(b.price)+'</strong>'+(b.oldPrice?' <span style="font-size:12.5px;color:#94a3b8;text-decoration:line-through;margin-left:4px;">'+esc(b.oldPrice)+'</span>':'')+'</div><a href="'+esc(b.url)+'" style="display:inline-block;padding:8px 16px;border-radius:7px;background:'+esc(accent)+';color:#fff;font-size:12px;font-weight:700;text-decoration:none;">'+esc(b.btnLabel)+'</a></td></tr></table>')+'</td></tr>';

      case 'cartitem':
        return '<tr><td'+tda+' style="'+td('12px 24px', cardBg, 'left')+'">'+wrap('<table role="presentation" width="100%" cellspacing="0" cellpadding="10" style="border:1px solid #cbd5e1;border-radius:8px;background:#ffffff;"><tr><td width="76"><img src="'+esc(b.src)+'" alt="'+esc(b.title)+'" style="width:68px;height:68px;border-radius:6px;display:block;object-fit:cover;"></td><td valign="middle"><div style="font-size:13.5px;font-weight:700;color:'+esc(hc)+';">'+esc(b.title)+'</div><div style="font-size:11.5px;color:#64748b;margin-top:2px;">'+esc(b.sku)+' &middot; Qty: '+esc(b.qty)+'</div></td><td align="right" valign="middle"><div style="font-size:15px;font-weight:800;color:'+esc(accent)+';margin-bottom:4px;">'+esc(b.price)+'</div><a href="'+esc(b.url)+'" style="display:inline-block;padding:6px 12px;border-radius:6px;background:'+esc(accent)+';color:#fff;font-size:11.5px;font-weight:700;text-decoration:none;">'+esc(b.btnLabel)+'</a></td></tr></table>')+'</td></tr>';

      case 'rating':
        var starRow = [1,2,3,4,5].map(function(n){
          return '<a href="'+esc(b.baseUrl)+'?score='+n+'" style="display:inline-block;padding:7px 11px;margin:2px;border-radius:6px;background:#ffffff;border:1px solid #cbd5e1;color:#f59e0b;font-size:14px;font-weight:800;text-decoration:none;">&#9733; '+n+'</a>';
        }).join('');
        return '<tr><td'+tda+' style="'+td('14px 24px', '#f8fafc', 'center')+'">'+wrap('<div style="font-size:14px;font-weight:700;color:'+esc(hc)+';margin-bottom:4px;">'+esc(b.title)+'</div><div style="font-size:12px;color:#64748b;margin-bottom:10px;">'+esc(b.subtitle)+'</div>'+starRow)+'</td></tr>';

      case 'ticket':
        return '<tr><td'+tda+' style="'+td('16px 24px', cardBg, 'center')+'">'+wrap('<div style="border:2px dashed '+esc(accent)+';border-radius:12px;padding:16px;background:#f8fafc;"><div style="font-size:11px;font-weight:800;letter-spacing:.08em;color:'+esc(accent)+';">OFFICIAL ENTRY PASS</div><div style="font-size:17px;font-weight:800;color:'+esc(hc)+';margin:4px 0;">'+esc(b.event)+'</div><div style="font-size:13px;color:#475569;margin-bottom:10px;">Holder: <strong>'+esc(b.holder)+'</strong> &middot; '+esc(b.seat)+'</div><div style="display:inline-block;padding:8px 18px;border-radius:8px;background:#0f172a;color:#38bdf8;font-family:monospace;font-size:18px;font-weight:800;letter-spacing:3px;margin-bottom:8px;">'+esc(b.passCode)+'</div><div style="font-size:12px;color:#64748b;margin-bottom:10px;">'+esc(b.dateText)+'</div><a href="'+esc(b.url)+'" style="display:inline-block;padding:8px 16px;border-radius:6px;background:'+esc(accent)+';color:#fff;font-size:12px;font-weight:700;text-decoration:none;">Open Pass</a></div>')+'</td></tr>';

      case 'referral':
        return '<tr><td'+tda+' style="'+td('16px 24px', cardBg, 'center')+'">'+wrap('<div style="padding:18px;border-radius:12px;background:#eff6ff;border:1px solid #bfdbfe;"><div style="font-size:17px;font-weight:800;color:'+esc(hc)+';margin-bottom:6px;">'+esc(b.heading)+'</div><div style="font-size:13px;color:'+esc(tc)+';margin-bottom:12px;line-height:1.5;">'+esc(b.body)+'</div><div style="margin-bottom:12px;"><span style="display:inline-block;padding:6px 14px;border-radius:6px;background:#ffffff;border:1px dashed '+esc(accent)+';font-family:monospace;font-weight:800;color:'+esc(accent)+';font-size:14px;">'+esc(b.code)+'</span></div><a href="'+esc(b.url)+'" style="display:inline-block;padding:9px 20px;border-radius:7px;background:'+esc(accent)+';color:#fff;font-size:12.5px;font-weight:700;text-decoration:none;">'+esc(b.btnLabel)+'</a></div>')+'</td></tr>';

      default: return '';
    }
  }

  function compileHtml(substitute){
    if (showRawHtml && customRawHtml.trim() !== '') {
      return substitute ? applyVars(customRawHtml) : customRawHtml;
    }
    var accent = val('phem-tpl-accent') || '#0284c7';
    var outerBg = val('phem-tpl-outerbg') || '#f1f5f9';
    var cardBg = val('phem-tpl-cardbg') || '#ffffff';
    var font = val('phem-tpl-font') || 'Arial,Helvetica,sans-serif';
    var width = Number(val('phem-tpl-width')) || 600;
    var radius = Number(val('phem-tpl-radius'));
    if (isNaN(radius)) radius = 10;
    var pre = val('phem-tpl-pre') || '';
    var subj = val('phem-tpl-subj') || 'Email Notification';
    var rows = blocks.map(function(b){ return renderBlockHtml(b, accent, cardBg); }).join('\n');
    var cssTag = globalCustomCss.trim() ? ('<'+'st'+'yle>' + globalCustomCss.replace(new RegExp('</?st'+'yle[^>]*>', 'gi'), '') + '</st'+'yle>') : '';
    var docHtml = '<!DOCTYPE html><ht'+'ml><he'+'ad><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><ti'+'tle>'+esc(subj)+'</ti'+'tle>'+cssTag+'</he'+'ad>'
      + '<bo'+'dy style="margin:0;padding:0;background:'+esc(outerBg)+';font-family:'+font+';">'
      + '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">'+esc(pre)+'</div>'
      + '<table role="presentation" width="100%" cellspacing="0" cellpadding="20" style="background:'+esc(outerBg)+';font-family:'+font+';"><tr><td align="center">'
      + '<table role="presentation" width="'+width+'" cellspacing="0" cellpadding="0" style="max-width:'+width+'px;width:100%;background:'+esc(cardBg)+';border-radius:'+radius+'px;overflow:hidden;border:1px solid #e2e8f0;font-family:'+font+';">'
      + rows
      + '</table></td></tr></table></bo'+'dy></ht'+'ml>';
    return substitute ? applyVars(docHtml) : docHtml;
  }

  function clientSpamChecks(subj, html, pre){
    var score = 100;
    var rows = [];
    var add = function(id, label, st, delta, tip, loc, fixTip, bIdx){
      score = Math.max(0, Math.min(100, score + delta));
      rows.push({id:id, label:label, status:st, delta:delta, tip:tip, location:loc||'Global', fix:fixTip||'', blockIdx: (typeof bIdx === 'number' ? bIdx : null)});
    };
    var styleRx = new RegExp('<sty'+'le[\\s\\S]*?<\\/sty'+'le>', 'gi');
    var scriptRx = new RegExp('<\\s*(?:scr'+'ipt|iframe|object|embed)\\b', 'i');
    var txt = html.replace(styleRx,'').replace(/<[^>]+>/g,' ').replace(/\s+/g,' ').trim();
    var words = txt ? txt.split(/\s+/).length : 0;
    var imgs = html.match(/<img\b[^>]*>/gi) || [];
    var links = html.match(/\bhref\s*=\s*["']([^"']+)["']/gi) || [];
    var kb = Math.round((html.length / 1024) * 10) / 10;

    var tEl = document.getElementById('phem-spam-telemetry');
    if (tEl) tEl.textContent = words + ' words · ' + imgs.length + ' imgs · ' + links.length + ' links · ' + kb + ' KB';

    // 1. Subject checks
    var sTrim = subj.trim();
    if (!sTrim) {
      add('subj_empty', 'Subject Line', 'bad', -25, 'Subject line is completely empty.', 'Subject', 'Auto-fill a descriptive subject.');
    } else if (sTrim.length < 8) {
      add('subj_short', 'Subject Specificity', 'warn', -6, 'Only ' + sTrim.length + ' chars — filters flag vague short subjects.', 'Subject', 'Use 25-60 clear characters.');
    } else if (sTrim.length > 78) {
      add('subj_len', 'Subject Length', 'bad', -12, sTrim.length + ' chars (desktop & mobile overflow).', 'Subject', 'Trim under 60 characters.');
    } else if (sTrim.length > 60) {
      add('subj_len', 'Subject Length', 'warn', -5, sTrim.length + ' chars (may truncate on mobile).', 'Subject', 'Keep <= 60 chars for full mobile visibility.');
    } else {
      add('subj_len', 'Subject Length', 'ok', 0, sTrim.length + ' chars — optimal inbox width.', 'Subject');
    }

    if (sTrim && /^(re|fwd|fw)\s*:/i.test(sTrim)) {
      add('subj_reply', 'Deceptive Re:/Fwd:', 'bad', -12, 'Fake reply/forward prefix triggers phishing rules.', 'Subject', 'Remove "Re:" / "Fwd:" prefix.');
    }
    if (sTrim && /[A-Z]{5,}/.test(sTrim) && sTrim === sTrim.toUpperCase()) {
      add('subj_caps', 'ALL-CAPS Yelling', 'bad', -15, 'All-caps subject strongly increases spam score.', 'Subject', 'Convert subject to normal Sentence case.');
    } else if ((sTrim.match(/!/g)||[]).length >= 2 || (sTrim.match(/\?/g)||[]).length >= 2 || sTrim.indexOf('$$$') >= 0) {
      add('subj_punct', 'Excessive Punctuation', 'warn', -10, 'Repeated !/? or $$$ signs trigger spam heuristics.', 'Subject', 'Remove duplicate ! / ? characters.');
    }

    // 2. Preheader check
    var pTrim = (pre || '').trim();
    if (!pTrim) {
      add('pre_empty', 'Preheader Snippet', 'warn', -5, 'Missing preheader causes inboxes to preview footer/HTML text.', 'Preheader', 'Auto-add concise summary preheader.');
    } else if (pTrim.toLowerCase() === sTrim.toLowerCase()) {
      add('pre_dup', 'Duplicate Preheader', 'warn', -4, 'Preheader repeats the exact Subject line.', 'Preheader', 'Write distinct supporting context.');
    } else {
      add('pre_ok', 'Preheader Snippet', 'ok', 0, pTrim.length + ' chars preheader ready.', 'Preheader');
    }

    // 3. Per-block targeted checks (exact Block #N location)
    var triggers = ['free money','act now','100% free','winner','click below','urgent action','claim now','wire transfer','no obligation','guaranteed','casino','viagra','million dollars','earn extra cash','risk free','limited time only','double your','account suspended','verify immediately','buy now'];
    var blockCapsHits = [];
    var blockHttpIdx = null;
    var blockMissingAltIdx = null;
    var blockContrastIdx = null;

    if (!showRawHtml) {
      blocks.forEach(function(b, idx){
        var bTxt = JSON.stringify(b).toLowerCase();
        var hit = triggers.find(function(w){ return bTxt.indexOf(w) >= 0; });
        if (hit) {
          add('blk_spam_' + idx, 'Spam Phrase in Block', 'bad', -10, 'Trigger "' + hit + '" found inside this block.', 'Block #' + (idx+1) + ' (' + b.type.toUpperCase() + ')', 'Rephrase "' + hit + '" to calm informational text.', idx);
        }
        var rawText = (b.title||'') + ' ' + (b.heading||'') + ' ' + (b.body||'') + ' ' + (b.text||'') + ' ' + (b.label||'');
        if (/[A-Z]{6,}/.test(rawText)) blockCapsHits.push(idx);
        if (blockHttpIdx === null && ((b.url && /^http:\/\//i.test(b.url)) || (b.src && /^http:\/\//i.test(b.src)) || (b.unsubUrl && /^http:\/\//i.test(b.unsubUrl)) || (b.website && /^http:\/\//i.test(b.website)))) {
          blockHttpIdx = idx;
        }
        if (blockMissingAltIdx === null && b.type === 'image' && (!b.alt || !String(b.alt).trim())) {
          blockMissingAltIdx = idx;
        }
        var fg = b.type === 'button' ? (b.btnColor || '#ffffff') : (b.textColor || (b.type === 'hero' ? '#ffffff' : ''));
        var bgC = b.type === 'button' ? (b.btnBg || val('phem-tpl-accent')) : (b.bg || '');
        if (fg && bgC) {
          var l1 = hexLum(fg), l2 = hexLum(bgC);
          if (l1 >= 0 && l2 >= 0 && Math.abs(l1 - l2) < 0.25) {
            blockContrastIdx = idx;
          }
        }
      });
    } else {
      var lowAll = (sTrim + ' ' + txt).toLowerCase();
      var rHits = triggers.filter(function(w){ return lowAll.indexOf(w) >= 0; });
      if (rHits.length) add('raw_spam', 'Spam Trigger Phrases', 'bad', -12, 'Found: ' + rHits.slice(0,5).join(', '), 'HTML Source', 'Remove hype/urgency words.');
    }

    if (triggers.some(function(w){ return sTrim.toLowerCase().indexOf(w) >= 0; })) {
      add('subj_spam', 'Spam Phrase in Subject', 'bad', -12, 'Promotional/urgency trigger phrase in Subject.', 'Subject', 'Use neutral, trustworthy wording.');
    }
    if (blockCapsHits.length) {
      add('blk_caps', 'Uppercase Shouting', 'warn', -5, 'Long ALL-CAPS words detected in content.', 'Block #' + (blockCapsHits[0]+1), 'Use normal mixed-case phrasing.', blockCapsHits[0]);
    }
    if (blockContrastIdx !== null) {
      add('blk_contrast', 'Low Color Contrast', 'warn', -6, 'Text color is too close to background color — hard to read.', 'Block #' + (blockContrastIdx+1), 'Auto-adjust text color for WCAG contrast.', blockContrastIdx);
    }

    // 4. HTML & CSS safety
    if (scriptRx.test(html)) {
      add('html_script', 'Blocked Active HTML', 'bad', -35, 'Embedded script/iframe/object detected — rejected by mail relays.', 'HTML Markup', 'Strip active script/iframe/object tags.');
    }
    if (/<form\b/i.test(html)) {
      add('html_form', 'Embedded Form Tag', 'warn', -10, '<form> blocks are disabled in most webmail clients.', 'HTML Markup', 'Use a CTA button link instead.');
    }
    if (/display\s*:\s*(?:flex|grid)|position\s*:\s*fixed/i.test(html)) {
      add('css_compat', 'Outlook CSS Warning', 'warn', -4, 'Custom HTML uses flex/grid/fixed CSS ignored by Outlook.', 'Custom CSS', 'Replace with table-based layout.');
    }

    // 5. Images, ratio, alt & HTTP links
    var noAlt = imgs.filter(function(t){ return !/\balt\s*=\s*["'][^"']+["']/i.test(t); }).length;
    if (imgs.length > 0 && words < 35) {
      add('img_ratio', 'Image-to-Text Ratio', 'warn', -14, 'Only ' + words + ' words with ' + imgs.length + ' image(s). Filters suspect image-spam.', 'Body Content', 'Write >= 40 helpful text words.');
    } else if (words < 12) {
      add('img_ratio', 'Low Text Volume', 'warn', -8, 'Only ' + words + ' total text words.', 'Body Content', 'Add more explanatory copy.');
    } else {
      add('img_ratio', 'Content Balance', 'ok', 0, words + ' words, ' + imgs.length + ' image(s).', 'Body Content');
    }
    if (noAlt > 0) {
      add('img_alt', 'Missing Image Alt', 'warn', -Math.min(12, noAlt * 5), noAlt + ' image(s) missing alt text.', blockMissingAltIdx !== null ? ('Block #'+(blockMissingAltIdx+1)) : 'Images', 'Add descriptive alt text.', blockMissingAltIdx);
    }

    var hasHttp = /href\s*=\s*["']http:\/\//i.test(html) || /src\s*=\s*["']http:\/\//i.test(html);
    if (hasHttp) {
      add('http_url', 'Insecure http:// URLs', 'warn', -12, 'Plain http:// links or image URLs lower sender trust.', blockHttpIdx !== null ? ('Block #'+(blockHttpIdx+1)) : 'Links/Images', 'Upgrade all http:// URLs to https://.', blockHttpIdx);
    } else {
      add('http_url', 'HTTPS Link Safety', 'ok', 0, 'All links and assets use HTTPS/safe schemes.', 'Links & Media');
    }

    if (/https?:\/\/(?:bit\.ly|tinyurl\.com|goo\.gl|t\.co|rb\.gy|\d+\.\d+\.\d+\.\d+)/i.test(html)) {
      add('short_url', 'Shortener / IP URL', 'bad', -15, 'Public URL shortener or raw IP link detected — major phishing flag.', 'Links', 'Use your own verified HTTPS domain.');
    }
    if (/placehold\.co|example\.com/i.test(html)) {
      add('dummy_domain', 'Placeholder Links/Assets', 'warn', -3, 'Template still points to example.com / placehold.co.', 'Links / Images', 'Replace sample URLs with your real domain before production send.');
    }

    // 6. Unresolved {{var}} check
    if (/\{\{\s*[a-zA-Z0-9_.-]+\s*\}\}/.test(subj + ' ' + html)) {
      add('unres_var', 'Unresolved {{Placeholder}}', 'bad', -12, 'Rendered output still contains raw {{...}} tags.', 'Preview Vars', 'Set all Preview Vars or check spelling.');
    }

    // 7. Unsubscribe + size
    var trans = document.getElementById('phem-tpl-trans');
    var isTrans = trans ? trans.checked : false;
    if (!isTrans && !/unsubscribe/i.test(html)) {
      add('unsub', 'Missing Unsubscribe Footer', 'bad', -12, 'Bulk/marketing email lacks an Unsubscribe link (CAN-SPAM/GDPR).', 'Footer', 'Auto-append compliant Email Footer or check Transactional.');
    } else {
      add('unsub', 'Footer Compliance', 'ok', 0, isTrans ? 'Transactional mode enabled.' : 'Unsubscribe footer present.', 'Footer');
    }
    if (kb >= 102) {
      add('size_kb', 'Gmail Clip Risk', 'warn', -12, kb + ' KB HTML will be clipped by Gmail (>= 102 KB).', 'Global HTML', 'Simplify or trim long HTML.');
    }

    return {score:score, rows:rows};
  }

  function renderSpamBox(res){
    var pill = document.getElementById('phem-spam-score');
    var box = document.getElementById('phem-spam-checks');
    var rows = res.rows || res.checks || [];
    lastFixActions = rows.map(function(r){ return r.id; });
    if (pill) {
      pill.textContent = res.score + ' / 100';
      pill.className = 'phem-pill ' + (res.score >= 85 ? 'ok' : (res.score >= 65 ? 'warn' : 'bad'));
    }
    if (box) {
      var fixable = {subj_empty:1, subj_reply:1, subj_caps:1, subj_punct:1, subj_len:1, pre_empty:1, blk_contrast:1, html_script:1, img_alt:1, http_url:1, unsub:1, script_tag:1, http_links:1, unsubscribe:1, subject_empty:1, subject_caps:1};
      box.innerHTML = rows.map(function(r){
        var st = r.status === 'pass' ? 'ok' : (r.status === 'fail' ? 'bad' : r.status);
        var cls = st === 'ok' ? 'ok' : (st === 'warn' ? 'warn' : 'bad');
        var locBadge = r.location ? '<span class="phem-spam-loc" '+(typeof r.blockIdx==='number' ? ('onclick="PHEMStudio.focusBlock('+r.blockIdx+')" title="Jump to block"') : '')+'>@ '+esc(r.location)+'</span>' : '';
        var deltaTxt = (r.delta && r.delta < 0) ? (' <span class="phem-muted">('+r.delta+')</span>') : '';
        var fixBtn = (st !== 'ok' && fixable[r.id]) ? '<button type="button" class="phem-btn phem-btn-sm phem-btn-accent" onclick="PHEMStudio.fixSpamIssue(\''+esc(r.id)+'\')">&#9889; Fix</button>' : '';
        return '<div class="phem-spam-row '+cls+'">'
          + '<div style="min-width:0;flex:1"><div><strong>'+esc(r.label)+'</strong>'+deltaTxt+locBadge+'</div>'
          + '<div class="phem-muted">'+esc(r.tip)+'</div>'
          + (r.fix ? '<div class="phem-spam-fix">Fix: '+esc(r.fix)+'</div>' : '')
          + '</div>'
          + '<div class="phem-inline" style="flex:0 0 auto">'+fixBtn+'<span class="phem-pill '+cls+'">'+esc(st.toUpperCase())+'</span></div>'
          + '</div>';
      }).join('');
    }
  }

  function renderPalette(){
    var p = document.getElementById('phem-block-palette');
    var cnt = document.getElementById('phem-elem-count');
    if (!p) return;
    var cat = val('phem-elem-cat') || 'all';
    var q = (val('phem-elem-search') || '').trim().toLowerCase();
    var filtered = PALETTE.filter(function(it){
      if (cat !== 'all' && it.cat !== cat) return false;
      return !q || it.label.toLowerCase().indexOf(q) >= 0 || it.type.toLowerCase().indexOf(q) >= 0 || it.cat.indexOf(q) >= 0;
    });
    if (cnt) cnt.textContent = String(filtered.length);
    if (!filtered.length) {
      p.innerHTML = '<div class="phem-muted" style="grid-column:1/-1;padding:6px">No matching element found.</div>';
      return;
    }
    p.innerHTML = filtered.map(function(it){
      return '<button type="button" class="phem-pal-item" draggable="true" data-type="'+it.type+'">+ '+esc(it.label)+'</button>';
    }).join('');
    p.querySelectorAll('.phem-pal-item').forEach(function(btn){
      btn.addEventListener('click', function(){
        if (studioPane !== 'edit' || canvasMode === 'raw') PHEMStudio.setCanvasMode('stage');
        blocks.push(blockDefaults(btn.dataset.type));
        activeBlockIdx = blocks.length - 1;
        PHEMStudio.renderBuilder();
      });
      btn.addEventListener('dragstart', function(){
        dragPaletteType = btn.dataset.type;
        dragFromIdx = null;
      });
    });
  }

  var STYLE_KEYS = {
    bg:1, bg2:1, gradOn:1, gradAngle:1, bgImg:1, textColor:1, headingColor:1,
    pad:1, padTop:1, padRight:1, padBottom:1, padLeft:1, marginTop:1, marginBottom:1, offsetX:1, boxWidth:1,
    align:1, fontFamily:1, fontSize:1, fontWeight:1, lineHeight:1, letterSpacing:1, textTransform:1,
    radius:1, borderStyle:1, borderWidth:1, borderColor:1, shadow:1,
    btnBg:1, btnColor:1, btnRadius:1, btnFull:1, customCss:1, cssClass:1, cssId:1,
    src:1, thumb:1, imgUrl:1, imgHref:1, imgWidth:1, imgRadius:1, alt:1, url:1, primaryUrl:1, secondaryUrl:1, ctaUrl:1, unsubUrl:1, leftSrc:1, rightSrc:1, leftUrl:1, rightUrl:1,
    prefUrl:1, mapImg:1, mapUrl:1, iosUrl:1, androidUrl:1, profileUrl:1, baseUrl:1, avatar:1, p1Src:1, p1Url:1, p2Src:1, p2Url:1, p3Src:1, p3Url:1
  };
  var LINK_FIELDS = {url:1, primaryUrl:1, secondaryUrl:1, ctaUrl:1, imgHref:1, unsubUrl:1, prefUrl:1, mapUrl:1, iosUrl:1, androidUrl:1, profileUrl:1, baseUrl:1, leftUrl:1, rightUrl:1, p1Url:1, p2Url:1, p3Url:1, website:1, facebook:1, instagram:1, youtube:1, github:1, xUrl:1, whatsapp:1};
  var IMG_FIELDS = {src:1, thumb:1, imgUrl:1, bgImg:1, avatar:1, mapImg:1, leftSrc:1, rightSrc:1, p1Src:1, p2Src:1, p3Src:1};

  function compressImageToBlock(file, b, targetKey){
    if (!file || !file.type || !file.type.startsWith('image/')) {
      banner('Please select a valid image file (JPG, PNG, WebP, GIF).', true);
      return;
    }
    var origKb = Math.round((file.size / 1024) * 10) / 10;
    var maxW = Number(val('phem-img-maxw')) || 600;
    var qual = Number(val('phem-img-qual')) || 0.72;
    var reader = new FileReader();
    reader.onload = function(){
      var img = new Image();
      img.onload = function(){
        var w = img.width, h = img.height;
        if (w > maxW && maxW > 0) {
          h = Math.max(1, Math.round((h * maxW) / w));
          w = maxW;
        }
        var cv = document.createElement('canvas');
        cv.width = w; cv.height = h;
        var ctx = cv.getContext('2d');
        ctx.drawImage(img, 0, 0, w, h);
        var mime = (file.type === 'image/png' && file.size < 45000) ? 'image/png' : 'image/jpeg';
        var b64 = cv.toDataURL(mime, qual);
        b[targetKey] = b64;
        if (!b.alt && (targetKey === 'src' || targetKey === 'imgUrl')) {
          b.alt = file.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ');
        }
        var compKb = Math.round(((b64.length * 0.75) / 1024) * 10) / 10;
        var savedPct = origKb > 0 ? Math.max(0, Math.round((1 - compKb / origKb) * 100)) : 0;
        customRawHtml = '';
        PHEMStudio.renderBuilder();
        banner('Image auto-compressed & converted to Base64: ' + origKb + 'KB -> ~' + compKb + 'KB (' + savedPct + '% smaller, ' + w + 'x' + h + 'px).');
      };
      img.src = String(reader.result || '');
    };
    reader.readAsDataURL(file);
  }

  function renderInspector(){
    var ins = document.getElementById('phem-block-inspector');
    if (!ins) return;
    var b = blocks[activeBlockIdx];
    if (!b) { ins.innerHTML = '<div class="phem-muted">Click any block on the Visual Stage to customize everything.</div>'; return; }

    var tabBtn = function(id, label){
      return '<button type="button" class="phem-btn phem-btn-xs'+(inspectorTab===id?' active':'')+'" onclick="PHEMStudio.setInspectorTab(\''+id+'\')">'+label+'</button>';
    };
    var head = '<div class="phem-ins-tabs">'
      + '<span style="font-size:12px;font-weight:700">#' + (activeBlockIdx+1) + ' ' + esc(b.type.toUpperCase()) + '</span>'
      + '<div class="phem-inline">'
      + tabBtn('content','Content')
      + tabBtn('box','Box &amp; Move')
      + tabBtn('style','Style &amp; FX')
      + tabBtn('media','Media &amp; Link')
      + tabBtn('css','Custom CSS')
      + '</div></div>';

    if (inspectorTab === 'box') {
      var curW = Number(b.boxWidth) || 100;
      var curPt = (b.padTop !== undefined && b.padTop !== '') ? Number(b.padTop) : (Number(b.pad)||16);
      var curPb = (b.padBottom !== undefined && b.padBottom !== '') ? Number(b.padBottom) : (Number(b.pad)||16);
      ins.innerHTML = head
        + '<div class="phem-inline"><span class="phem-muted">Quick Position:</span>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.moveBlock('+activeBlockIdx+',-99)">To Top</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.moveBlock('+activeBlockIdx+',-1)">&#9650; Up</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.moveBlock('+activeBlockIdx+',1)">&#9660; Down</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.moveBlock('+activeBlockIdx+',99)">To Bottom</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.dupBlock('+activeBlockIdx+')">&#10697; Clone</button>'
        + '</div>'
        + '<div class="phem-style-grid">'
        + '<label class="phem-lbl">Element Width ('+curW+'%)<input type="range" min="30" max="100" value="'+curW+'" data-bkey="boxWidth"></label>'
        + '<label class="phem-lbl">Horizontal Offset ('+(Number(b.offsetX)||0)+'%)<input type="range" min="0" max="35" value="'+(Number(b.offsetX)||0)+'" data-bkey="offsetX"></label>'
        + '<label class="phem-lbl">Content Align<select data-bkey="align"><option value="left"'+(b.align==='left'?' selected':'')+'>Left</option><option value="center"'+(b.align==='center'?' selected':'')+'>Center</option><option value="right"'+(b.align==='right'?' selected':'')+'>Right</option></select></label>'
        + (b.type === 'spacer' ? '<label class="phem-lbl">Spacer Height ('+(Number(b.pad)||20)+'px)<input type="range" min="4" max="120" value="'+(Number(b.pad)||20)+'" data-bkey="pad"></label>' : '<label class="phem-lbl">Margin Top / Bottom (px)<div class="phem-row-2"><input type="number" data-bkey="marginTop" placeholder="Top 0" value="'+esc(b.marginTop||'')+'"><input type="number" data-bkey="marginBottom" placeholder="Bot 0" value="'+esc(b.marginBottom||'')+'"></div></label>')
        + '</div>'
        + '<div class="phem-row-4">'
        + '<label class="phem-lbl">Pad Top<input type="number" data-bkey="padTop" min="0" max="96" value="'+curPt+'"></label>'
        + '<label class="phem-lbl">Pad Right<input type="number" data-bkey="padRight" min="0" max="72" value="'+esc(b.padRight!==undefined?b.padRight:24)+'"></label>'
        + '<label class="phem-lbl">Pad Bottom<input type="number" data-bkey="padBottom" min="0" max="96" value="'+curPb+'"></label>'
        + '<label class="phem-lbl">Pad Left<input type="number" data-bkey="padLeft" min="0" max="72" value="'+esc(b.padLeft!==undefined?b.padLeft:24)+'"></label>'
        + '</div>';
    } else if (inspectorTab === 'style') {
      var defCard = val('phem-tpl-cardbg') || '#ffffff';
      var defAcc = val('phem-tpl-accent') || '#0284c7';
      var isBtn = b.type === 'button' || b.type === 'dualbtn' || b.type === 'coupon' || b.type === 'pricing';
      ins.innerHTML = head + '<div class="phem-style-grid">'
        + '<label class="phem-lbl">Background 1<div class="phem-color-box"><input type="color" data-bkey="bg" value="'+esc(b.bg || defCard)+'"><span>'+esc(b.bg||defCard)+'</span></div></label>'
        + '<label class="phem-lbl">Gradient End BG<div class="phem-color-box"><input type="color" data-bkey="bg2" value="'+esc(b.bg2 || '#0f172a')+'"><span>'+esc(b.bg2||'#0f172a')+'</span></div></label>'
        + '<label class="phem-lbl">Enable Gradient &amp; Angle<div class="phem-inline"><label class="phem-chk"><input type="checkbox" data-bchk="gradOn"'+(b.gradOn?' checked':'')+'><span>Grad</span></label><input type="number" data-bkey="gradAngle" placeholder="135" min="0" max="360" value="'+esc(b.gradAngle||135)+'"></div></label>'
        + '<label class="phem-lbl">Heading Color<div class="phem-color-box"><input type="color" data-bkey="headingColor" value="'+esc(b.headingColor || '#0f172a')+'"><span>'+esc(b.headingColor||'#0f172a')+'</span></div></label>'
        + '<label class="phem-lbl">Text Color<div class="phem-color-box"><input type="color" data-bkey="textColor" value="'+esc(b.textColor || '#334155')+'"><span>'+esc(b.textColor||'#334155')+'</span></div></label>'
        + '<label class="phem-lbl">Font Size / Line Height<div class="phem-row-2"><input type="number" data-bkey="fontSize" placeholder="px" min="10" max="52" value="'+esc(b.fontSize||'')+'"><input type="number" step="0.1" data-bkey="lineHeight" placeholder="1.5" min="1" max="2.5" value="'+esc(b.lineHeight||'')+'"></div></label>'
        + '<label class="phem-lbl">Font Weight &amp; Transform<div class="phem-row-2"><select data-bkey="fontWeight"><option value="">Auto</option><option value="400"'+(b.fontWeight==='400'?' selected':'')+'>400</option><option value="600"'+(b.fontWeight==='600'?' selected':'')+'>600</option><option value="800"'+(b.fontWeight==='800'?' selected':'')+'>800</option></select><select data-bkey="textTransform"><option value="none">Normal</option><option value="uppercase"'+(b.textTransform==='uppercase'?' selected':'')+'>UPPER</option><option value="capitalize"'+(b.textTransform==='capitalize'?' selected':'')+'>Title</option></select></div></label>'
        + '<label class="phem-lbl">Letter Spacing / Radius<div class="phem-row-2"><input type="number" data-bkey="letterSpacing" placeholder="0px" min="-2" max="10" value="'+esc(b.letterSpacing||'')+'"><input type="number" data-bkey="radius" placeholder="Radius" min="0" max="36" value="'+esc(b.radius||'')+'"></div></label>'
        + '<label class="phem-lbl">Border (px / style)<div class="phem-row-2"><input type="number" data-bkey="borderWidth" min="0" max="8" placeholder="0px" value="'+esc(b.borderWidth||'')+'"><select data-bkey="borderStyle"><option value="none"'+(b.borderStyle==='none'||!b.borderStyle?' selected':'')+'>None</option><option value="solid"'+(b.borderStyle==='solid'?' selected':'')+'>Solid</option><option value="dashed"'+(b.borderStyle==='dashed'?' selected':'')+'>Dashed</option><option value="dotted"'+(b.borderStyle==='dotted'?' selected':'')+'>Dotted</option></select></div></label>'
        + '<label class="phem-lbl">Border Color &amp; Shadow<div class="phem-row-2"><input type="color" data-bkey="borderColor" value="'+esc(b.borderColor||'#cbd5e1')+'"><select data-bkey="shadow"><option value="">No Shadow</option><option value="sm"'+(b.shadow==='sm'?' selected':'')+'>Soft</option><option value="md"'+(b.shadow==='md'?' selected':'')+'>Elevated</option><option value="glow"'+(b.shadow==='glow'?' selected':'')+'>Accent Glow</option></select></div></label>'
        + (isBtn ? '<label class="phem-lbl">Button BG<div class="phem-color-box"><input type="color" data-bkey="btnBg" value="'+esc(b.btnBg || defAcc)+'"><span>'+esc(b.btnBg||defAcc)+'</span></div></label><label class="phem-lbl">Button Text<div class="phem-color-box"><input type="color" data-bkey="btnColor" value="'+esc(b.btnColor || '#ffffff')+'"><span>'+esc(b.btnColor||'#ffffff')+'</span></div></label>' : '')
        + '</div>'
        + (b.type === 'button' ? '<div class="phem-row-2"><label class="phem-chk"><input type="checkbox" data-bchk="btnFull"'+(b.btnFull?' checked':'')+'><span>Full-Width Button</span></label><label class="phem-lbl">Button Radius<input type="number" data-bkey="btnRadius" value="'+esc(b.btnRadius!==undefined?b.btnRadius:8)+'"></label></div>' : '')
        + '<div class="phem-inline"><button type="button" class="phem-btn phem-btn-sm" onclick="PHEMStudio.resetBlockStyle()">Reset Block Styles</button></div>';
    } else if (inspectorTab === 'media') {
      var imgKey = b.src !== undefined ? 'src' : (b.thumb !== undefined ? 'thumb' : (b.imgUrl !== undefined ? 'imgUrl' : 'bgImg'));
      var linkKeys = Object.keys(b).filter(function(k){ return LINK_FIELDS[k]; });
      var imgKeys = Object.keys(b).filter(function(k){ return IMG_FIELDS[k]; });
      if (imgKeys.indexOf('bgImg') < 0) imgKeys.push('bgImg');
      ins.innerHTML = head
        + '<div class="phem-upload-box">'
        + '<div style="font-size:11.5px;font-weight:700">Photo Auto-Compressor &rarr; Base64 Embed</div>'
        + '<div class="phem-row-3">'
        + '<label class="phem-lbl">Target Field<select id="phem-img-target">' + imgKeys.map(function(k){ return '<option value="'+esc(k)+'"'+(k===imgKey?' selected':'')+'>'+esc(k)+'</option>'; }).join('') + '</select></label>'
        + '<label class="phem-lbl">Max Width<select id="phem-img-maxw"><option value="400">400px</option><option value="600" selected>600px</option><option value="800">800px</option><option value="1200">1200px</option></select></label>'
        + '<label class="phem-lbl">Quality<select id="phem-img-qual"><option value="0.55">Light (55%)</option><option value="0.72" selected>Balanced (72%)</option><option value="0.88">High (88%)</option></select></label>'
        + '</div>'
        + '<input type="file" id="phem-img-upload" accept="image/*">'
        + '<small class="phem-muted">Select any JPG/PNG/WebP photo — automatically resizes, compresses &amp; embeds as Base64 data URI.</small>'
        + '</div>'
        + '<div class="phem-style-grid">'
        + imgKeys.map(function(k){ return '<label class="phem-lbl">'+esc(k)+' (URL / Base64)<input type="text" data-bkey="'+esc(k)+'" value="'+esc(b[k]||'')+'" placeholder="https://... or data:image/..."></label>'; }).join('')
        + (b.alt !== undefined ? '<label class="phem-lbl">Alt Text<input type="text" data-bkey="alt" value="'+esc(b.alt||'')+'"></label>' : '')
        + (b.imgWidth !== undefined ? '<label class="phem-lbl">Image Width (% or px)<input type="number" data-bkey="imgWidth" value="'+esc(b.imgWidth||100)+'"></label>' : '')
        + linkKeys.map(function(k){ return '<label class="phem-lbl">Link: '+esc(k)+'<input type="url" data-bkey="'+esc(k)+'" value="'+esc(b[k]||'')+'" placeholder="https://..."></label>'; }).join('')
        + '</div>';
      var upEl = document.getElementById('phem-img-upload');
      if (upEl) {
        upEl.addEventListener('change', function(){
          var f = upEl.files && upEl.files[0];
          var tgt = val('phem-img-target') || imgKey;
          if (f) compressImageToBlock(f, b, tgt);
        });
      }
    } else if (inspectorTab === 'css') {
      ins.innerHTML = head
        + '<div class="phem-row-2">'
        + '<label class="phem-lbl">CSS Class (class=&quot;...&quot;)<input type="text" data-bkey="cssClass" value="'+esc(b.cssClass||'')+'" placeholder="e.g. hero-card card-highlight"></label>'
        + '<label class="phem-lbl">Element ID (id=&quot;...&quot;)<input type="text" data-bkey="cssId" value="'+esc(b.cssId||'')+'" placeholder="e.g. main-cta"></label>'
        + '</div>'
        + '<label class="phem-lbl">Selected Block Inline CSS (applied to cell &lt;td&gt;)<textarea rows="2" data-bkey="customCss" placeholder="e.g. border-left: 6px solid #0284c7; letter-spacing: 0.4px;">'+esc(b.customCss||'')+'</textarea></label>'
        + '<label class="phem-lbl">Global Email CSS Rules (&lt;he'+'ad&gt; styles)<textarea id="phem-global-css-box" rows="3" placeholder=".card-highlight{ border:2px solid #0284c7!important; } @media only screen and (max-width:600px){ table{width:100%!important;} }">'+esc(globalCustomCss)+'</textarea></label>'
        + '<div class="phem-ins-chips">'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.injectCssPreset(\'mobile\')">+ Mobile Stack CSS</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.injectCssPreset(\'dark\')">+ Dark Mode Query</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.injectCssPreset(\'hover\')">+ Button Hover CSS</button>'
        + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.injectCssPreset(\'card\')">+ Card Glow Class</button>'
        + '</div>';
      var gcss = document.getElementById('phem-global-css-box');
      if (gcss) {
        gcss.addEventListener('input', function(){
          globalCustomCss = gcss.value;
          customRawHtml = '';
          PHEMStudio.renderPreviewOnly();
        });
      }
    } else {
      var keys = Object.keys(b).filter(function(k){ return k !== 'type' && !STYLE_KEYS[k]; });
      if (!keys.length) {
        ins.innerHTML = head + '<div class="phem-muted">No text fields on this block — switch to <b>Box &amp; Move</b>, <b>Style &amp; FX</b>, or <b>Media &amp; Link</b>.</div>';
      } else {
        ins.innerHTML = head + keys.map(function(k){
          if (k === 'html') {
            return '<label class="phem-lbl">HTML Tags &amp; Structure<textarea rows="5" data-bkey="html">'+esc(b[k])+'</textarea>'
              + '<div class="phem-ins-chips">'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'div\')">+ &lt;div&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'h2\')">+ &lt;h2&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'p\')">+ &lt;p&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'ul\')">+ &lt;ul&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'ol\')">+ &lt;ol&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'table\')">+ &lt;table&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'badge\')">+ &lt;span&gt; Badge</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'code\')">+ &lt;code&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'blockquote\')">+ &lt;blockquote&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'img\')">+ &lt;img&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'a\')">+ &lt;a&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertHtmlSnippet(\'hr\')">+ &lt;hr&gt;</button>'
              + '</div></label>';
          }
          if (k === 'items' || k === 'rows' || k === 'faqs' || k === 'links' || k === 'steps' || k === 'code') {
            var hint = (k === 'rows' || k === 'faqs' || k === 'links') ? 'One item per line, separate with |' : 'Multiline text';
            return '<label class="phem-lbl">'+esc(k)+' <small class="phem-muted">('+hint+')</small><textarea rows="4" data-bkey="'+esc(k)+'">'+esc(b[k])+'</textarea></label>';
          }
          if (k === 'striped') {
            return '<label class="phem-chk"><input type="checkbox" data-bchk="striped"'+(b.striped!==false?' checked':'')+'><span>Striped Zebra Table Rows</span></label>';
          }
          if (k === 'listType') {
            return '<label class="phem-lbl">List Style<select data-bkey="listType"><option value="check"'+(b[k]==='check'?' selected':'')+'>Checkmark (&#10004;)</option><option value="bullet"'+(b[k]==='bullet'?' selected':'')+'>Bulleted (&lt;ul&gt;)</option><option value="number"'+(b[k]==='number'?' selected':'')+'>Numbered (&lt;ol&gt;)</option></select></label>';
          }
          if (k === 'body' || k === 'text' || k === 'subtitle' || k === 'quote' || k === 'perks') {
            return '<label class="phem-lbl">'+esc(k)+'<textarea rows="3" data-bkey="'+esc(k)+'">'+esc(b[k])+'</textarea>'
              + '<div class="phem-ins-chips">'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'{{name}}\')">+ {{name}}</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'{{company}}\')">+ {{company}}</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'<b>bold</b>\')">+ &lt;b&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'<i>italic</i>\')">+ &lt;i&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'<u>underline</u>\')">+ &lt;u&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'<code>code</code>\')">+ &lt;code&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'<mark>highlight</mark>\')">+ &lt;mark&gt;</button>'
              + '<button type="button" class="phem-mini-chip" onclick="PHEMStudio.insertToken(\''+esc(k)+'\',\'<a href=&quot;https://example.com&quot;>link</a>\')">+ Link</button>'
              + '</div></label>';
          }
          if (k === 'tone') {
            return '<label class="phem-lbl">Tone<select data-bkey="tone"><option value="info"'+(b[k]==='info'?' selected':'')+'>Info</option><option value="ok"'+(b[k]==='ok'?' selected':'')+'>Success</option><option value="warn"'+(b[k]==='warn'?' selected':'')+'>Warning</option></select></label>';
          }
          if (k === 'mediaSide') {
            return '<label class="phem-lbl">Image Position<select data-bkey="mediaSide"><option value="left"'+(b[k]==='left'?' selected':'')+'>Image Left</option><option value="right"'+(b[k]==='right'?' selected':'')+'>Image Right</option></select></label>';
          }
          return '<label class="phem-lbl">'+esc(k)+'<input type="text" data-bkey="'+esc(k)+'" value="'+esc(b[k])+'"></label>';
        }).join('');
      }
    }

    ins.querySelectorAll('[data-bkey]').forEach(function(inp){
      inp.addEventListener('input', function(){
        b[inp.dataset.bkey] = inp.value;
        var span = inp.nextElementSibling;
        if (inp.type === 'color' && span && span.tagName === 'SPAN') span.textContent = inp.value;
        customRawHtml = '';
        if (canvasMode === 'stage') renderVisualStage();
        PHEMStudio.renderPreviewOnly();
      });
    });
    ins.querySelectorAll('[data-bchk]').forEach(function(chk){
      chk.addEventListener('change', function(){
        b[chk.dataset.bchk] = chk.checked;
        customRawHtml = '';
        if (canvasMode === 'stage') renderVisualStage();
        PHEMStudio.renderPreviewOnly();
      });
    });
  }

  function renderVisualStage(){
    var st = document.getElementById('phem-visual-stage');
    if (!st) return;
    var accent = val('phem-tpl-accent') || '#0284c7';
    var cardBg = val('phem-tpl-cardbg') || '#ffffff';
    var outerBg = val('phem-tpl-outerbg') || '#f1f5f9';
    var width = Number(val('phem-tpl-width')) || 600;
    st.style.background = outerBg;
    if (!blocks.length) {
      st.innerHTML = '<div class="phem-stage-sheet" style="padding:24px;text-align:center;color:#64748b">Drag or click elements from the left palette onto this Canva-style stage.</div>';
      st.ondragover = function(e){ e.preventDefault(); };
      st.ondrop = function(e){
        if (dragPaletteType) { e.preventDefault(); blocks.push(blockDefaults(dragPaletteType)); activeBlockIdx = blocks.length-1; dragPaletteType=null; PHEMStudio.renderBuilder(); }
      };
      return;
    }
    var sheetHtml = blocks.map(function(b, idx){
      var rawRow = applyVars(renderBlockHtml(b, accent, cardBg));
      return '<div class="phem-st-node'+(idx===activeBlockIdx?' active':'')+'" draggable="true" data-idx="'+idx+'">'
        + '<div class="phem-st-tools">'
        + '<span class="phem-st-tag">#'+(idx+1)+' '+esc(b.type.toUpperCase())+'</span>'
        + '<button type="button" onclick="event.stopPropagation();PHEMStudio.moveBlock('+idx+',-1)" title="Move Up">&#9650;</button>'
        + '<button type="button" onclick="event.stopPropagation();PHEMStudio.moveBlock('+idx+',1)" title="Move Down">&#9660;</button>'
        + '<button type="button" onclick="event.stopPropagation();PHEMStudio.dupBlock('+idx+')" title="Duplicate">&#10697;</button>'
        + '<button type="button" onclick="event.stopPropagation();PHEMStudio.delBlock('+idx+')" title="Delete">&times;</button>'
        + '</div>'
        + '<div class="phem-st-inner"><table role="presentation" cellspacing="0" cellpadding="0">' + rawRow + '</table></div>'
        + '<div class="phem-resizer-b" data-resize="v" data-idx="'+idx+'" title="Drag up/down to resize padding height"></div>'
        + '<div class="phem-resizer-r" data-resize="h" data-idx="'+idx+'" title="Drag left/right to resize element width %"></div>'
        + '</div>';
    }).join('');
    st.innerHTML = '<div class="phem-stage-sheet" style="background:'+esc(cardBg)+'">' + sheetHtml + '</div>';

    st.querySelectorAll('.phem-st-node').forEach(function(node){
      var idx = Number(node.dataset.idx);
      node.addEventListener('click', function(e){
        if (e.target && e.target.closest('a')) e.preventDefault();
        activeBlockIdx = idx;
        renderVisualStage();
        renderCanvas();
        renderInspector();
      });
      node.addEventListener('dblclick', function(e){
        if (e.target && e.target.closest('a')) e.preventDefault();
        activeBlockIdx = idx;
        inspectorTab = 'content';
        renderInspector();
        var f = document.querySelector('#phem-block-inspector input[type="text"], #phem-block-inspector textarea');
        if (f) f.focus();
      });
      node.addEventListener('dragstart', function(e){
        if (e.target && e.target.dataset && e.target.dataset.resize) { e.preventDefault(); return; }
        dragFromIdx = idx; dragPaletteType = null;
      });
      node.addEventListener('dragover', function(e){ e.preventDefault(); node.classList.add('dragover'); });
      node.addEventListener('dragleave', function(){ node.classList.remove('dragover'); });
      node.addEventListener('drop', function(e){
        e.preventDefault();
        node.classList.remove('dragover');
        if (dragPaletteType) {
          blocks.splice(idx + 1, 0, blockDefaults(dragPaletteType));
          activeBlockIdx = idx + 1;
          dragPaletteType = null;
          PHEMStudio.renderBuilder();
        } else if (dragFromIdx !== null && dragFromIdx !== idx) {
          var mv = blocks.splice(dragFromIdx, 1)[0];
          blocks.splice(idx, 0, mv);
          activeBlockIdx = idx;
          dragFromIdx = null;
          PHEMStudio.renderBuilder();
        }
      });
    });

    st.querySelectorAll('[data-resize]').forEach(function(hdl){
      hdl.addEventListener('mousedown', function(e){
        e.preventDefault();
        e.stopPropagation();
        var idx = Number(hdl.dataset.idx);
        var mode = hdl.dataset.resize;
        var b = blocks[idx];
        if (!b) return;
        var startY = e.clientY, startX = e.clientX;
        var startPad = Number(b.padTop !== undefined && b.padTop !== '' ? b.padTop : (b.pad || 18));
        var startW = Number(b.boxWidth) || 100;
        var onMove = function(ev){
          if (mode === 'v') {
            var np = Math.max(4, Math.min(96, startPad + Math.round((ev.clientY - startY) / 2)));
            if (b.type === 'spacer') { b.pad = String(np); }
            else { b.padTop = String(np); b.padBottom = String(np); }
          } else {
            var nw = Math.max(30, Math.min(100, startW + Math.round((ev.clientX - startX) / 4)));
            b.boxWidth = String(nw);
          }
          renderVisualStage();
          PHEMStudio.renderPreviewOnly();
        };
        var onUp = function(){
          window.removeEventListener('mousemove', onMove);
          window.removeEventListener('mouseup', onUp);
          renderInspector();
        };
        window.addEventListener('mousemove', onMove);
        window.addEventListener('mouseup', onUp);
      });
    });

    st.ondragover = function(e){ e.preventDefault(); };
    st.ondrop = function(e){
      if ((e.target === st || e.target.classList.contains('phem-stage-sheet')) && dragPaletteType) {
        e.preventDefault();
        blocks.push(blockDefaults(dragPaletteType));
        activeBlockIdx = blocks.length - 1;
        dragPaletteType = null;
        PHEMStudio.renderBuilder();
      }
    };
  }

  function renderCanvas(){
    var c = document.getElementById('phem-canvas-blocks');
    if (!c) return;
    c.innerHTML = blocks.map(function(b, idx){
      var summary = b.title || b.heading || b.label || b.brand || b.plan || b.code || b.orderId || b.text || b.type;
      return '<div class="phem-cblock'+(idx===activeBlockIdx?' active':'')+'" draggable="true" data-idx="'+idx+'">'
        + '<div><b>#'+(idx+1)+' '+esc(b.type.toUpperCase())+'</b> <span class="phem-muted">'+esc(String(summary).slice(0,32))+'</span></div>'
        + '<div class="phem-inline">'
        + '<button type="button" class="phem-btn phem-btn-sm" onclick="event.stopPropagation();PHEMStudio.moveBlock('+idx+',-1)">&#9650;</button>'
        + '<button type="button" class="phem-btn phem-btn-sm" onclick="event.stopPropagation();PHEMStudio.moveBlock('+idx+',1)">&#9660;</button>'
        + '<button type="button" class="phem-btn phem-btn-sm" onclick="event.stopPropagation();PHEMStudio.dupBlock('+idx+')">&#10697;</button>'
        + '<button type="button" class="phem-btn phem-btn-sm phem-btn-danger" onclick="event.stopPropagation();PHEMStudio.delBlock('+idx+')">&times;</button>'
        + '</div></div>';
    }).join('');
    c.querySelectorAll('.phem-cblock').forEach(function(row){
      var idx = Number(row.dataset.idx);
      row.addEventListener('click', function(){ activeBlockIdx = idx; renderCanvas(); renderVisualStage(); renderInspector(); });
      row.addEventListener('dragstart', function(){ dragFromIdx = idx; dragPaletteType = null; });
      row.addEventListener('dragover', function(e){ e.preventDefault(); row.classList.add('dragover'); });
      row.addEventListener('dragleave', function(){ row.classList.remove('dragover'); });
      row.addEventListener('drop', function(e){
        e.preventDefault();
        row.classList.remove('dragover');
        if (dragPaletteType) {
          showRawHtml = false;
          blocks.splice(idx + 1, 0, blockDefaults(dragPaletteType));
          activeBlockIdx = idx + 1;
          dragPaletteType = null;
          PHEMStudio.renderBuilder();
        } else if (dragFromIdx !== null && dragFromIdx !== idx) {
          var moved = blocks.splice(dragFromIdx, 1)[0];
          blocks.splice(idx, 0, moved);
          activeBlockIdx = idx;
          dragFromIdx = null;
          PHEMStudio.renderBuilder();
        }
      });
    });
    c.ondragover = function(e){ e.preventDefault(); };
    c.ondrop = function(e){
      if (e.target === c && dragPaletteType) {
        e.preventDefault();
        showRawHtml = false;
        blocks.push(blockDefaults(dragPaletteType));
        activeBlockIdx = blocks.length - 1;
        dragPaletteType = null;
        PHEMStudio.renderBuilder();
      }
    };
  }

  function renderSavedTemplates(list){
    var el = document.getElementById('phem-saved-tpls');
    if (!el) return;
    if (!list || !list.length) { el.innerHTML = '<div class="phem-muted">No custom templates saved yet.</div>'; return; }
    el.innerHTML = list.map(function(t){
      return '<div class="phem-cblock" style="padding:6px 8px"><span>'+esc(t.name)+'</span><span class="phem-inline">'
        + '<button type="button" class="phem-btn phem-btn-sm" data-load="'+esc(t.slug)+'">Load</button>'
        + '<button type="button" class="phem-btn phem-btn-sm phem-btn-danger" data-del="'+esc(t.slug)+'">Del</button></span></div>';
    }).join('');
    el.querySelectorAll('[data-load]').forEach(function(b){
      b.onclick = function(){
        var tpl = list.find(function(x){ return x.slug === b.dataset.load; });
        if (!tpl) return;
        setVal('phem-tpl-name', tpl.name);
        setVal('phem-tpl-subj', tpl.subject);
        setVal('phem-tpl-pre', tpl.preheader);
        try {
          var pb = JSON.parse(tpl.blocks_json || '[]');
          if (Array.isArray(pb) && pb.length) { blocks = pb; showRawHtml = false; customRawHtml = ''; }
          else { showRawHtml = true; customRawHtml = tpl.html || ''; }
        } catch(_) { showRawHtml = true; customRawHtml = tpl.html || ''; }
        activeBlockIdx = 0;
        PHEMStudio.renderBuilder();
        banner('Loaded saved template: ' + tpl.name);
      };
    });
    el.querySelectorAll('[data-del]').forEach(function(b){
      b.onclick = function(){
        post('phem_delete_template', {slug: b.dataset.del}).then(function(d){
          renderSavedTemplates(d.templates || []);
          banner('Template deleted.');
        });
      };
    });
  }

  function hydrateProfiles(d){
    if (!d || !d.ok) { banner((d && d.error) || 'Failed to load Mail Studio.', true); return; }
    var p = d.profiles || {};
    var s = p.smtp || {}, im = p.imap || {}, po = p.pop || {};
    setVal('phem-smtp-host', s.host); setVal('phem-smtp-port', s.port || 587);
    setVal('phem-smtp-secure', s.secure || (Number(s.port)===465?'ssl':'tls'));
    setVal('phem-smtp-user', s.username); setVal('phem-smtp-pass', s.password);
    setVal('phem-smtp-from', s.from_email || s.username); setVal('phem-smtp-fromname', s.from_name || 'MyStack');
    var sv = document.getElementById('phem-smtp-verify'); if (sv) sv.checked = s.verify_peer !== false;
    if (!val('phem-send-from')) setVal('phem-send-from', s.from_email || s.username);
    if (!val('phem-send-name')) setVal('phem-send-name', s.from_name || 'MyStack');

    setVal('phem-imap-host', im.host); setVal('phem-imap-port', im.port || 993);
    setVal('phem-imap-secure', im.secure || '/ssl'); setVal('phem-imap-folder', im.folder || 'INBOX');
    setVal('phem-imap-user', im.username); setVal('phem-imap-pass', im.password);
    var iv = document.getElementById('phem-imap-verify'); if (iv) iv.checked = im.verify_peer !== false;

    setVal('phem-pop-host', po.host); setVal('phem-pop-port', po.port || 995);
    setVal('phem-pop-secure', po.secure || '/pop3/ssl');
    setVal('phem-pop-user', po.username); setVal('phem-pop-pass', po.password);
    var pv = document.getElementById('phem-pop-verify'); if (pv) pv.checked = po.verify_peer !== false;

    var c = d.capabilities || {};
    var capsEl = document.getElementById('phem-caps');
    if (capsEl) {
      capsEl.innerHTML = [
        ['Sockets', c.stream_socket_client, 'TCP/TLS Native'],
        ['OpenSSL', c.openssl, 'SSL/STARTTLS'],
        ['ext-imap', c.ext_imap, c.ext_imap ? 'Installed' : 'Using Native Socket Fallback'],
        ['PHWK Queue', c.phwk, 'Background Queue Ready']
      ].map(function(x){
        return '<span class="phem-pill '+(x[1]?'ok':'warn')+'">'+esc(x[0])+': '+esc(x[2])+'</span>';
      }).join('');
    }
    renderSavedTemplates(d.templates || []);
  }

  function collectProfiles(){
    return {
      smtp: {
        host: val('phem-smtp-host'), port: Number(val('phem-smtp-port')) || 587,
        secure: val('phem-smtp-secure'), username: val('phem-smtp-user'),
        password: val('phem-smtp-pass'), from_email: val('phem-smtp-from'),
        from_name: val('phem-smtp-fromname'),
        verify_peer: Boolean(document.getElementById('phem-smtp-verify') && document.getElementById('phem-smtp-verify').checked)
      },
      imap: {
        host: val('phem-imap-host'), port: Number(val('phem-imap-port')) || 993,
        secure: val('phem-imap-secure'), folder: val('phem-imap-folder') || 'INBOX',
        username: val('phem-imap-user'), password: val('phem-imap-pass'),
        verify_peer: Boolean(document.getElementById('phem-imap-verify') && document.getElementById('phem-imap-verify').checked)
      },
      pop: {
        host: val('phem-pop-host'), port: Number(val('phem-pop-port')) || 995,
        secure: val('phem-pop-secure'), username: val('phem-pop-user'),
        password: val('phem-pop-pass'),
        verify_peer: Boolean(document.getElementById('phem-pop-verify') && document.getElementById('phem-pop-verify').checked)
      }
    };
  }

  var PRESET_CATALOG = {
    welcome: {cat:'auth', label:'Welcome Onboarding', name:'Welcome Onboarding', subj:'Welcome to {{company}}, {{name}}!', pre:'Your workspace is ready.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Welcome Aboard'},
      {type:'hero', title:'Welcome, {{name}}!', subtitle:'Your new account is live and ready to use.', bg:'#0284c7'},
      {type:'list', title:'Getting Started Checklist', listType:'check', items:"Complete your profile details\nConnect your domain & team\nSend your first live email"},
      {type:'features', leftTitle:'Fast Setup', leftBody:'No external libs required.', rightTitle:'TLS Security', rightBody:'Encrypted delivery.'},
      {type:'button', label:'Open My Dashboard', url:'https://example.com/dashboard', align:'center'},
      {type:'footer', company:'{{company}}', address:'Dhaka, Bangladesh', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    otp: {cat:'auth', label:'OTP / 2FA Code', name:'OTP / 2FA Verification', subj:'Your {{company}} verification code is {{otp}}', pre:'Valid for 10 minutes.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Security Verification'},
      {type:'text', heading:'Hello {{name}},', body:'Use the one-time verification code below to finish signing in:'},
      {type:'otp', title:'One-Time Security Code', code:'{{otp}}', note:'Expires in 10 minutes. Ignore if you did not request this.'},
      {type:'notice', tone:'warn', text:'Never share this verification code with anyone, including support staff.'},
      {type:'footer', company:'{{company}}', address:'Security Team', unsubUrl:'https://example.com/security'}
    ]},
    reset: {cat:'auth', label:'Password Reset', name:'Password Reset', subj:'Reset your {{company}} password', pre:'Click inside to set a new password.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Account Recovery'},
      {type:'text', heading:'Hi {{name}},', body:'We received a request to reset your account password. Click below to choose a new password.'},
      {type:'button', label:'Reset Password', url:'https://example.com/reset-password', align:'center'},
      {type:'notice', tone:'info', text:'If you did not request a password reset, no action is required.'},
      {type:'footer', company:'{{company}}', address:'Account Safety', unsubUrl:'https://example.com/support'}
    ]},
    verify_email: {cat:'auth', label:'Verify Email Link', name:'Verify Email Address', subj:'Confirm your email for {{company}}', pre:'One click to activate your account.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Email Confirmation'},
      {type:'hero', title:'Confirm Your Email', subtitle:'Click the verification button below to activate full access.', bg:'#0f766e'},
      {type:'button', label:'Verify Email Now', url:'https://example.com/verify', align:'center'},
      {type:'footer', company:'{{company}}', address:'Identity Guard', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    security_alert: {cat:'auth', label:'Security Login Alert', name:'New Login Alert', subj:'New sign-in detected on {{company}}', pre:'Review device and location details.', blocks:[
      {type:'header', brand:'{{company}} Security', tagline:'Login Notification'},
      {type:'notice', tone:'warn', text:'A new login occurred on your account moments ago.'},
      {type:'table', caption:'Session Details', headers:'Field | Value', rows:"Browser | Chrome on Windows\nLocation | Dhaka, BD\nTime | Just now", striped:true},
      {type:'dualbtn', primaryLabel:'Yes, It Was Me', primaryUrl:'https://example.com/ok', secondaryLabel:'Secure Account', secondaryUrl:'https://example.com/lock', align:'center'},
      {type:'footer', company:'{{company}}', address:'Security Center', unsubUrl:'https://example.com/security'}
    ]},
    magic_link: {cat:'auth', label:'Magic Login Link', name:'Magic Sign-In Link', subj:'Sign in to {{company}} in one click', pre:'No password required — link expires in 15m.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Passwordless Sign-In'},
      {type:'text', heading:'Hi {{name}},', body:'Click the secure link below to log straight into your dashboard.'},
      {type:'button', label:'Sign In to {{company}}', url:'https://example.com/magic', align:'center'},
      {type:'footer', company:'{{company}}', address:'Auth Service', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    invoice: {cat:'ecom', label:'Order Receipt', name:'Order Confirmation', subj:'Receipt for Order {{order_id}} — {{company}}', pre:'Thank you for your purchase!', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Order Receipt'},
      {type:'hero', title:'Payment Confirmed', subtitle:'Order {{order_id}} is now being processed.', bg:'#059669'},
      {type:'invoice', orderId:'{{order_id}}', item:'Pro Workspace Plan (Annual)', amount:'$49.00', total:'$49.00'},
      {type:'button', label:'Download PDF Invoice', url:'https://example.com/orders', align:'center'},
      {type:'footer', company:'{{company}}', address:'Billing Department', unsubUrl:'https://example.com/billing'}
    ]},
    shipped: {cat:'ecom', label:'Order Shipped', name:'Order Shipped & Tracking', subj:'Your order {{order_id}} is on the way!', pre:'Track your courier package live.', blocks:[
      {type:'header', brand:'{{company}} Store', tagline:'Shipment Dispatched'},
      {type:'hero', title:'On Its Way!', subtitle:'Package {{order_id}} has left our fulfillment center.', bg:'#0284c7'},
      {type:'table', caption:'Delivery Summary', headers:'Courier | Tracking ID | ETA', rows:"Pathao / Steadfast | TRK-{{otp}} | 1-2 Days", striped:false},
      {type:'button', label:'Track My Package', url:'https://example.com/track', align:'center'},
      {type:'footer', company:'{{company}}', address:'Fulfillment Hub', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    cart_abandon: {cat:'ecom', label:'Abandoned Cart', name:'Cart Reminder', subj:'Forgot something in your {{company}} cart?', pre:'Reserve your items before stock runs low.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Saved Cart'},
      {type:'split', title:'Your Items Are Waiting', body:'Complete checkout in seconds and unlock an extra 10% savings.', ctaLabel:'Resume Checkout', ctaUrl:'https://example.com/cart', src:'https://placehold.co/260x200/0284c7/ffffff?text=Saved+Cart', mediaSide:'left'},
      {type:'coupon', code:'CART10', note:'Use code at checkout within 24 hours.'},
      {type:'footer', company:'{{company}}', address:'Storefront', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    flash_sale: {cat:'ecom', label:'Flash Sale Timer', name:'24h Flash Sale', subj:'24-Hour Flash Sale starts now — up to 40% off!', pre:'Countdown active — grab yours now.', blocks:[
      {type:'header', brand:'{{company}} Deals', tagline:'Limited Offer'},
      {type:'countdown', title:'FLASH SALE ENDS IN', days:'00', hours:'18', mins:'30', url:'https://example.com/sale', ctaLabel:'Shop Flash Deals'},
      {type:'gallery', leftTitle:'Starter Bundle', leftPrice:'$29', leftSrc:'https://placehold.co/260x160/0284c7/ffffff?text=Starter', leftUrl:'https://example.com/a', rightTitle:'Creator Kit', rightPrice:'$59', rightSrc:'https://placehold.co/260x160/059669/ffffff?text=Creator', rightUrl:'https://example.com/b'},
      {type:'footer', company:'{{company}}', address:'Store Offers', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    back_in_stock: {cat:'ecom', label:'Back in Stock', name:'Restock Alert', subj:'Good news, {{name}} — your saved item is back!', pre:'Limited units available now.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Inventory Alert'},
      {type:'image', src:'https://placehold.co/600x210/059669/ffffff?text=Back+In+Stock', alt:'Restocked product banner'},
      {type:'text', heading:'Back by Popular Demand', body:'The item on your wishlist just restocked. Order early before it sells out again.'},
      {type:'button', label:'Buy Now', url:'https://example.com/shop', align:'center'},
      {type:'footer', company:'{{company}}', address:'Online Store', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    review_request: {cat:'ecom', label:'Review Request', name:'Customer Review Ask', subj:'How was your recent order {{order_id}}?', pre:'Share quick 1-minute feedback.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Customer Feedback'},
      {type:'text', heading:'Hi {{name}},', body:'We hope you are enjoying your purchase! Would you mind rating your experience?'},
      {type:'quote', quote:'Fast delivery and crystal clear build quality!', author:'Verified Customer', src:''},
      {type:'button', label:'Leave a 5-Star Review', url:'https://example.com/review', align:'center'},
      {type:'footer', company:'{{company}}', address:'Store Care', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    trial_ending: {cat:'saas', label:'Trial Expiring', name:'Free Trial Ending Soon', subj:'3 days left in your {{company}} Pro trial', pre:'Keep all your projects and workflows active.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Trial Notice'},
      {type:'notice', tone:'warn', text:'Your 14-day Pro trial expires in 3 days.'},
      {type:'pricing', plan:'Pro Cloud Plan', price:'$29/mo', badge:'SAVE 20% ANNUAL', perks:'Unlimited routes · Live Studio · Worker Queue', btnLabel:'Activate Pro Plan', url:'https://example.com/billing'},
      {type:'footer', company:'{{company}}', address:'SaaS Billing', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    team_invite: {cat:'saas', label:'Team Invite', name:'Workspace Team Invite', subj:'You have been invited to join {{company}}', pre:'Collaborate with your engineering team.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Team Collaboration'},
      {type:'hero', title:'Join Your Team', subtitle:'{{name}} invited you to collaborate inside {{company}}.', bg:'#4f46e5'},
      {type:'list', title:'Your Workspace Access', listType:'check', items:"Shared live Visual Builder\nShared DB Studio & Cron jobs\nReal-time logs & delivery monitor"},
      {type:'button', label:'Accept Team Invite', url:'https://example.com/invite', align:'center'},
      {type:'footer', company:'{{company}}', address:'Workspace Admin', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    release_notes: {cat:'saas', label:'Release Changelog', name:'Product Release Notes', subj:'{{company}} Update: Visual Tables, Lists & HTML Tags', pre:'Explore the newest shipping features.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Changelog v2'},
      {type:'text', heading:'What Shipped This Week', body:'We rolled out major workflow and performance improvements requested by developers.'},
      {type:'list', title:'Release Highlights', listType:'bullet', items:"<b>Email Studio:</b> Unified visual canvas + live inbox preview\n<b>Elements:</b> List, Data Table & custom HTML Tag blocks\n<b>Deliverability:</b> Strict real-time audit & auto-fix"},
      {type:'button', label:'Read Release Notes', url:'https://example.com/releases', align:'center'},
      {type:'footer', company:'{{company}}', address:'Engineering Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    weekly_digest: {cat:'saas', label:'Weekly KPI Digest', name:'Weekly Analytics Digest', subj:'Your {{company}} weekly stats are ready', pre:'Traffic, deliverability, and conversion highlights.', blocks:[
      {type:'header', brand:'{{company}} Analytics', tagline:'Weekly Digest'},
      {type:'stats', m1Val:'99.8%', m1Lbl:'Delivery Rate', m2Val:'14,820', m2Lbl:'Emails Sent', m3Val:'41.2%', m3Lbl:'Open Rate'},
      {type:'table', caption:'Top Campaigns', headers:'Campaign | Sent | CTR', rows:"Onboarding Drip | 4,200 | 8.4%\nInvoice Receipts | 8,900 | 12.1%\nRelease Digest | 1,720 | 6.5%", striped:true},
      {type:'button', label:'Open Analytics Dashboard', url:'https://example.com/analytics', align:'center'},
      {type:'footer', company:'{{company}}', address:'Metrics Service', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    webhook_fail: {cat:'saas', label:'API / Webhook Alert', name:'Webhook Error Alert', subj:'[Action Required] Webhook delivery failing on {{company}}', pre:'Retry threshold exceeded on production endpoint.', blocks:[
      {type:'header', brand:'{{company}} Dev', tagline:'Webhook Monitor'},
      {type:'notice', tone:'warn', text:'Webhook endpoint returned HTTP 502 three consecutive times.'},
      {type:'table', caption:'Error Trace', headers:'Endpoint | Last Status | Retries', rows:"/api/hooks/pay | 502 Bad Gateway | 3 / 5", striped:false},
      {type:'button', label:'Inspect Logs', url:'https://example.com/logs', align:'center'},
      {type:'footer', company:'{{company}}', address:'Platform Ops', unsubUrl:'https://example.com/alerts'}
    ]},
    api_limit: {cat:'saas', label:'Usage Quota Alert', name:'API Usage Quota 85%', subj:'Heads up: 85% monthly quota used on {{company}}', pre:'Upgrade or top-up before hitting limits.', blocks:[
      {type:'header', brand:'{{company}} Cloud', tagline:'Quota Monitor'},
      {type:'stats', m1Val:'85%', m1Lbl:'Used Quota', m2Val:'85,000', m2Lbl:'Requests Used', m3Val:'15,000', m3Lbl:'Remaining'},
      {type:'button', label:'Increase Plan Limit', url:'https://example.com/upgrade', align:'center'},
      {type:'footer', company:'{{company}}', address:'Cloud Platform', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    subscription_renew: {cat:'finance', label:'Plan Renewal', name:'Subscription Renewed', subj:'Subscription renewed — {{company}} ({{order_id}})', pre:'Receipt and next billing date inside.', blocks:[
      {type:'header', brand:'{{company}} Billing', tagline:'Auto-Renewal Receipt'},
      {type:'invoice', orderId:'{{order_id}}', item:'Monthly Cloud Subscription', amount:'$29.00', total:'$29.00'},
      {type:'filecard', title:'Invoice_{{order_id}}.pdf', meta:'Official Tax Receipt · PDF', btnLabel:'Download PDF', url:'https://example.com/invoice.pdf'},
      {type:'footer', company:'{{company}}', address:'Billing Team', unsubUrl:'https://example.com/billing'}
    ]},
    payment_failed: {cat:'finance', label:'Payment Failed', name:'Action Required: Card Declined', subj:'Payment failed for {{company}} subscription', pre:'Update payment method to avoid service pause.', blocks:[
      {type:'header', brand:'{{company}} Billing', tagline:'Payment Notice'},
      {type:'notice', tone:'warn', text:'Your recent renewal charge was declined. Please update your card within 48 hours.'},
      {type:'button', label:'Update Payment Method', url:'https://example.com/billing/card', align:'center'},
      {type:'footer', company:'{{company}}', address:'Accounts Receivable', unsubUrl:'https://example.com/billing'}
    ]},
    payout_sent: {cat:'finance', label:'Payout Deposited', name:'Seller Payout Sent', subj:'Your payout of $420.00 is on its way!', pre:'Transfer initiated to your bank account.', blocks:[
      {type:'header', brand:'{{company}} Finance', tagline:'Payout Notice'},
      {type:'hero', title:'Payout Initiated: $420.00', subtitle:'Reference {{order_id}} · Arrives in 1-2 business days.', bg:'#059669'},
      {type:'table', caption:'Settlement Summary', headers:'Metric | Value', rows:"Gross Sales | $450.00\nPlatform Fee | -$30.00\nNet Payout | $420.00", striped:true},
      {type:'footer', company:'{{company}}', address:'Payout Desk', unsubUrl:'https://example.com/finance'}
    ]},
    refund_issued: {cat:'finance', label:'Refund Issued', name:'Refund Confirmation', subj:'Refund processed for Order {{order_id}}', pre:'Funds will post to your card within 3-5 days.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Refund Notice'},
      {type:'notice', tone:'ok', text:'Full refund for {{order_id}} has been issued cleanly.'},
      {type:'text', heading:'Hello {{name}},', body:'Your card ending in ****4242 has been credited. Bank posting times vary from 3 to 5 business days.'},
      {type:'footer', company:'{{company}}', address:'Billing Support', unsubUrl:'https://example.com/support'}
    ]},
    tax_statement: {cat:'finance', label:'Tax / Statement', name:'Annual Billing Statement', subj:'Your 2026 Annual Statement from {{company}}', pre:'Download consolidated receipts and VAT summary.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Annual Tax Statement'},
      {type:'filecard', title:'2026_Annual_Statement.pdf', meta:'Verified Statement · 310 KB', btnLabel:'Download Statement', url:'https://example.com/statement.pdf'},
      {type:'footer', company:'{{company}}', address:'Finance & Tax', unsubUrl:'https://example.com/billing'}
    ]},
    support: {cat:'support', label:'Ticket Resolved', name:'Support Ticket Reply', subj:'Update on your support request ({{order_id}})', pre:'Our team has replied to your ticket.', blocks:[
      {type:'header', brand:'{{company}} Support', tagline:'Ticket {{order_id}}'},
      {type:'text', heading:'Hi {{name}},', body:'Thank you for contacting us! We reviewed your issue and applied the fix to your account.'},
      {type:'notice', tone:'ok', text:'Status: Resolved — reply directly to this email if you need anything else.'},
      {type:'button', label:'View Ticket Thread', url:'https://example.com/tickets', align:'center'},
      {type:'footer', company:'{{company}}', address:'Customer Success', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    ticket_opened: {cat:'support', label:'Ticket Received', name:'Support Ticket Opened', subj:'[Ticket {{order_id}}] We received your message', pre:'Typical reply time is under 2 hours.', blocks:[
      {type:'header', brand:'{{company}} Helpdesk', tagline:'Ticket Confirmation'},
      {type:'text', heading:'Hi {{name}},', body:'Our engineers received ticket {{order_id}}. You can add screenshots or replies directly by replying here.'},
      {type:'footer', company:'{{company}}', address:'Help Desk', unsubUrl:'https://example.com/tickets'}
    ]},
    maintenance: {cat:'support', label:'Maintenance Notice', name:'Scheduled Maintenance', subj:'Planned maintenance window — {{company}}', pre:'Short 15-minute upgrade scheduled this Sunday.', blocks:[
      {type:'header', brand:'{{company}} Status', tagline:'Infrastructure Notice'},
      {type:'notice', tone:'info', text:'Maintenance scheduled Sunday 02:00 UTC (duration ~15 minutes).'},
      {type:'list', title:'Affected Systems', listType:'bullet', items:"Database read replicas upgrade\nZero data loss expected\nReal-time status at status.example.com"},
      {type:'footer', company:'{{company}}', address:'Site Reliability', unsubUrl:'https://example.com/status'}
    ]},
    incident_update: {cat:'support', label:'Outage / Incident', name:'Incident Postmortem', subj:'Resolved: Elevated API latency on {{company}}', pre:'All services are now back to normal.', blocks:[
      {type:'header', brand:'{{company}} Status', tagline:'Incident Report'},
      {type:'notice', tone:'ok', text:'Incident fully mitigated — all endpoints operating at 100%.'},
      {type:'text', heading:'Summary', body:'We mitigated an upstream DNS spike and added redundant health-check routing to prevent recurrence.'},
      {type:'footer', company:'{{company}}', address:'Reliability Team', unsubUrl:'https://example.com/status'}
    ]},
    csat_survey: {cat:'support', label:'Feedback / NPS Ask', name:'Quick Feedback Survey', subj:'Quick question, {{name}}: How did we do?', pre:'Tap one option to help us improve.', blocks:[
      {type:'header', brand:'{{company}} Care', tagline:'1-Click Survey'},
      {type:'text', heading:'How satisfied are you with our support?', body:'Your rating directly shapes what we build next.'},
      {type:'dualbtn', primaryLabel:'Great Experience', primaryUrl:'https://example.com/csat?v=5', secondaryLabel:'Could Be Better', secondaryUrl:'https://example.com/csat?v=2', align:'center'},
      {type:'footer', company:'{{company}}', address:'Customer Care', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    webinar_invite: {cat:'events', label:'Webinar Invite', name:'Live Webinar Invitation', subj:'Join us live: Building Fast Apps with {{company}}', pre:'Reserve your free seat — live Q&A included.', blocks:[
      {type:'header', brand:'{{company}} Events', tagline:'Live Workshop'},
      {type:'video', title:'Sneak Peek: Live Architecture Demo', thumb:'https://placehold.co/600x230/0f172a/38bdf8?text=Live+Webinar+Demo', url:'https://example.com/webinar', caption:'Save your seat — Thursday 8:00 PM'},
      {type:'list', title:'What You Will Learn', listType:'check', items:"Zero-dependency fullstack architecture\nLive email deliverability hardening\nOpen live Q&A with maintainers"},
      {type:'button', label:'Reserve Free Seat', url:'https://example.com/register', align:'center'},
      {type:'footer', company:'{{company}}', address:'Events Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    event_ticket: {cat:'events', label:'Event Pass / Booking', name:'Event Ticket Confirmation', subj:'Your pass for {{company}} Summit ({{order_id}})', pre:'Show your booking pass code at check-in.', blocks:[
      {type:'header', brand:'{{company}} Summit', tagline:'Digital Entry Pass'},
      {type:'otp', title:'Gate Check-In Pass Code', code:'PASS-{{otp}}', note:'VIP Front Row · Hall A · Doors open 9:00 AM'},
      {type:'table', caption:'Schedule Overview', headers:'Time | Session | Room', rows:"09:30 | Opening Keynote | Main Hall\n11:00 | Architecture Lab | Studio B", striped:true},
      {type:'footer', company:'{{company}}', address:'Convention Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    course_enroll: {cat:'events', label:'Course Enrollment', name:'LMS Course Enrollment', subj:'Enrolled! Start learning on {{company}} Academy', pre:'Your first lesson and downloadable workbook inside.', blocks:[
      {type:'header', brand:'{{company}} Academy', tagline:'Course Confirmed'},
      {type:'hero', title:'You Are Enrolled!', subtitle:'Welcome to Full-Stack PHP & Modern UI Engineering.', bg:'#7c3aed'},
      {type:'audio', title:'Lesson 01: Orientation & Toolkit Setup', artist:'Instructor Audio Guide', duration:'12:15', thumb:'https://placehold.co/100x100/7c3aed/ffffff?text=Lesson+1', url:'https://example.com/course'},
      {type:'button', label:'Start Module 1', url:'https://example.com/classroom', align:'center'},
      {type:'footer', company:'{{company}}', address:'Online Learning', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    appointment: {cat:'events', label:'Booking Reminder', name:'Appointment Reminder', subj:'Reminder: Your session tomorrow with {{company}}', pre:'Meeting details & reschedule link inside.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Booking Reminder'},
      {type:'table', caption:'Appointment Details', headers:'Detail | Confirmed', rows:"Client | {{name}}\nBooking ID | {{order_id}}\nMode | Online Video Call", striped:false},
      {type:'dualbtn', primaryLabel:'Join Meeting', primaryUrl:'https://example.com/meet', secondaryLabel:'Reschedule', secondaryUrl:'https://example.com/reschedule', align:'center'},
      {type:'footer', company:'{{company}}', address:'Booking Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    newsletter: {cat:'marketing', label:'Monthly Digest', name:'Monthly Newsletter', subj:'What is new at {{company}} this month', pre:'New templates, speed gains, and tips inside.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Product Digest'},
      {type:'image', src:'https://placehold.co/600x200/0284c7/ffffff?text=Monthly+Digest', alt:'Monthly product highlights'},
      {type:'text', heading:'Hello {{name}},', body:'Here are the top updates shipping this month for your applications.'},
      {type:'coupon', code:'MYSTACK20', note:'20% off upgrades this week.'},
      {type:'button', label:'Read Full Changelog', url:'https://example.com/changelog', align:'center'},
      {type:'footer', company:'{{company}}', address:'Newsletter Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    product_launch: {cat:'marketing', label:'Product Launch', name:'New Feature Launch', subj:'Introducing {{company}} Studio 2.0', pre:'Faster builder, custom HTML tags & 100% spam audit.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Major Launch'},
      {type:'hero', title:'Meet Studio 2.0', subtitle:'Craft pixel-perfect responsive emails without touching raw table boilerplates.', bg:'#0284c7'},
      {type:'htmltag', tagLabel:'Launch Badge Highlight', html:'<div style="padding:12px 16px;border-left:4px solid #0284c7;background:#eff6ff;border-radius:6px;"><strong>New:</strong> Supports visual drag-resize, data tables, lists, custom HTML tags, and instant mobile previews.</div>'},
      {type:'button', label:'Try Studio 2.0 Free', url:'https://example.com/studio', align:'center'},
      {type:'social', label:'Follow us:', website:'https://example.com', github:'https://github.com/mystack-framework', xUrl:'https://x.com'},
      {type:'footer', company:'{{company}}', address:'Marketing Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    vip_waitlist: {cat:'marketing', label:'VIP Waitlist', name:'Early Access Invite', subj:'You are off the waitlist! Welcome to {{company}} VIP', pre:'Claim your early-bird founding member perk.', blocks:[
      {type:'header', brand:'{{company}} VIP', tagline:'Early Access'},
      {type:'text', heading:'Hi {{name}},', body:'Thanks for waiting patiently! Your private invite link is active for the next 72 hours.'},
      {type:'coupon', code:'FOUNDER30', note:'Lifetime 30% founding member discount.'},
      {type:'button', label:'Claim My VIP Spot', url:'https://example.com/vip', align:'center'},
      {type:'footer', company:'{{company}}', address:'Community Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    black_friday: {cat:'marketing', label:'Mega Offer / Pricing', name:'Seasonal Mega Offer', subj:'Final hours: 50% off {{company}} Annual Plans', pre:'Lowest annual pricing of the year.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Annual Special'},
      {type:'countdown', title:'MEGA OFFER CLOSES SOON', days:'01', hours:'06', mins:'15', url:'https://example.com/offer', ctaLabel:'Unlock 50% Off'},
      {type:'pricing', plan:'All-Access Annual', price:'$14/mo', badge:'50% OFF', perks:'Full Studio · All Presets · Worker Cron · Priority Support', btnLabel:'Upgrade Now', url:'https://example.com/checkout'},
      {type:'footer', company:'{{company}}', address:'Promotions', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    session_revoked: {cat:'auth', label:'Session Terminated', name:'Security Session Revoked', subj:'All active sessions signed out on {{company}}', pre:'Security reset completed for your account.', blocks:[
      {type:'header', brand:'{{company}} Security', tagline:'Session Protection'},
      {type:'notice', tone:'ok', text:'All active browser & mobile sessions were signed out safely.'},
      {type:'button', label:'Sign Back In Securely', url:'https://example.com/login', align:'center'},
      {type:'footer', company:'{{company}}', address:'Security Operations', unsubUrl:'https://example.com/security'}
    ]},
    recovery_codes: {cat:'auth', label:'2FA Recovery Codes', name:'2FA Recovery Keys Ready', subj:'Store your {{company}} backup recovery keys safely', pre:'Download and save your emergency backup codes.', blocks:[
      {type:'header', brand:'{{company}} Vault', tagline:'2FA Recovery Setup'},
      {type:'codeblock', label:'Sample Recovery Reference', code:'REC-9182-772A\nREC-4410-883B\nREC-5520-119C'},
      {type:'notice', tone:'warn', text:'Keep these offline. Each recovery code can only be used once.'},
      {type:'footer', company:'{{company}}', address:'Identity Guard', unsubUrl:'https://example.com/security'}
    ]},
    account_closed: {cat:'auth', label:'Account Deactivated', name:'Account Closure Confirmed', subj:'Your {{company}} account has been deactivated', pre:'Data retention & reactivation window details inside.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Account Status'},
      {type:'text', heading:'Goodbye for now, {{name}}', body:'Your workspace has been deactivated cleanly. You can reactivate anytime within 30 days.'},
      {type:'button', label:'Reactivate Account', url:'https://example.com/restore', align:'center'},
      {type:'footer', company:'{{company}}', address:'Member Support', unsubUrl:'https://example.com/support'}
    ]},
    out_for_delivery: {cat:'ecom', label:'Out for Delivery', name:'Delivery Today Alert', subj:'Arriving today: Order {{order_id}} from {{company}}', pre:'Your rider is nearby — check delivery timeline.', blocks:[
      {type:'header', brand:'{{company}} Delivery', tagline:'Out for Delivery Today'},
      {type:'timeline', title:'Live Delivery Milestones', steps:"08:15 AM — Dispatched to Dhaka Hub\n10:40 AM — Out with Courier Rider\nToday — Estimated Drop-off"},
      {type:'button', label:'Live Map Tracking', url:'https://example.com/track', align:'center'},
      {type:'footer', company:'{{company}}', address:'Logistics Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    delivered_photo: {cat:'ecom', label:'Delivered + Proof', name:'Package Delivered', subj:'Delivered! Order {{order_id}} arrived safely', pre:'Confirm receipt or leave a quick rating.', blocks:[
      {type:'header', brand:'{{company}} Store', tagline:'Delivery Complete'},
      {type:'hero', title:'Package Delivered!', subtitle:'Left at front desk · Order {{order_id}}.', bg:'#059669'},
      {type:'rating', title:'Rate your delivery experience', subtitle:'Tap below to score courier speed & packaging:', baseUrl:'https://example.com/rate'},
      {type:'footer', company:'{{company}}', address:'Order Care', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    wishlist_drop: {cat:'ecom', label:'Price Drop Alert', name:'Wishlist Price Dropped', subj:'Price dropped 25% on your saved {{company}} item!', pre:'Featured wishlist product now on markdown.', blocks:[
      {type:'header', brand:'{{company}} Wishlist', tagline:'Price Alert'},
      {type:'product', badge:'25% OFF TODAY', title:'Pro Creator Studio Bundle', desc:'Saved in your wishlist — limited stock available at today’s discount.', price:'$59.00', oldPrice:'$79.00', src:'https://placehold.co/240x200/0284c7/ffffff?text=Price+Drop', btnLabel:'Grab Before Gone', url:'https://example.com/deal'},
      {type:'footer', company:'{{company}}', address:'Online Store', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    rma_return: {cat:'ecom', label:'Return / RMA Label', name:'Return Approved & Label', subj:'Return approved for Order {{order_id}}', pre:'Download your prepaid return shipping label.', blocks:[
      {type:'header', brand:'{{company}} Returns', tagline:'RMA {{order_id}}'},
      {type:'notice', tone:'ok', text:'Your return request is approved! Print the prepaid slip below.'},
      {type:'filecard', title:'Prepaid_Return_Label_{{order_id}}.pdf', meta:'Print & drop off within 7 days', btnLabel:'Download Return Label', url:'https://example.com/rma.pdf'},
      {type:'footer', company:'{{company}}', address:'Returns Center', unsubUrl:'https://example.com/support'}
    ]},
    api_key_rotated: {cat:'saas', label:'API Key Rotated', name:'API Credential Rotated', subj:'[Security] Production API Key rotated on {{company}}', pre:'Confirm your backend uses the new credential.', blocks:[
      {type:'header', brand:'{{company}} API', tagline:'Credential Update'},
      {type:'callout', tag:'KEY ROTATED', title:'Previous Key Revoked Cleanly', body:'Your new token prefix <code>pk_live_84***</code> is active across all endpoints.'},
      {type:'codeblock', label:'Quick Env Update', code:'MYSTACK_API_KEY=pk_live_84920_your_new_secret'},
      {type:'footer', company:'{{company}}', address:'Developer Platform', unsubUrl:'https://example.com/security'}
    ]},
    export_ready: {cat:'saas', label:'Data Export Ready', name:'CSV / Backup Export Ready', subj:'Your requested {{company}} data archive is ready', pre:'Download your CSV/JSON archive before expiry.', blocks:[
      {type:'header', brand:'{{company}} Exports', tagline:'Archive Complete'},
      {type:'filecard', title:'workspace_export_{{order_id}}.zip', meta:'Compressed CSV + JSON · 4.8 MB', btnLabel:'Download Archive', url:'https://example.com/export.zip'},
      {type:'notice', tone:'info', text:'Secure download link expires in 48 hours.'},
      {type:'footer', company:'{{company}}', address:'Cloud Storage', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    onboarding_drip: {cat:'saas', label:'Onboarding Progress', name:'Day-3 Setup Progress', subj:'You are 75% done setting up {{company}}, {{name}}!', pre:'One last step to unlock full automation.', blocks:[
      {type:'header', brand:'{{company}} Guide', tagline:'Onboarding Checklist'},
      {type:'progress', title:'Workspace Launch Readiness', percent:'75', statusText:'3 of 4 checklist items finished', ctaLabel:'Finish Final Step', url:'https://example.com/setup'},
      {type:'bento3', c1Title:'Connect DB', c1Body:'Done ✔', c2Title:'Configure Mail', c2Body:'Done ✔', c3Title:'Enable Cron', c3Body:'Pending step'},
      {type:'footer', company:'{{company}}', address:'Customer Success', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    plan_downgrade: {cat:'saas', label:'Plan Updated', name:'Plan Tier Changed', subj:'Subscription change confirmed on {{company}}', pre:'Summary of your updated feature limits.', blocks:[
      {type:'header', brand:'{{company}} Billing', tagline:'Plan Adjustment'},
      {type:'table', caption:'Updated Quota Summary', headers:'Feature | New Limit', rows:"Team Seats | 3 Members\nMonthly Emails | 10,000\nRetention | 30 Days", striped:true},
      {type:'footer', company:'{{company}}', address:'Billing Desk', unsubUrl:'https://example.com/billing'}
    ]},
    bank_verified: {cat:'finance', label:'Bank / ACH Verified', name:'Payout Bank Account Verified', subj:'Your payout bank account is now verified', pre:'Automated settlements are ready to run.', blocks:[
      {type:'header', brand:'{{company}} Finance', tagline:'KYB / Bank Check'},
      {type:'notice', tone:'ok', text:'Micro-deposit verification succeeded! Automatic payouts are enabled.'},
      {type:'table', caption:'Account Profile', headers:'Bank | Ending | Currency', rows:"City Bank PLC | ****8812 | USD / BDT", striped:false},
      {type:'footer', company:'{{company}}', address:'Treasury Team', unsubUrl:'https://example.com/finance'}
    ]},
    low_balance: {cat:'finance', label:'Low Wallet Balance', name:'Low Account Credit Alert', subj:'Wallet credits below $10 on {{company}}', pre:'Top up credits to keep queued campaigns running.', blocks:[
      {type:'header', brand:'{{company}} Wallet', tagline:'Balance Warning'},
      {type:'notice', tone:'warn', text:'Current balance: $6.40 — less than 2 days of estimated usage.'},
      {type:'button', label:'Top Up Wallet Now', url:'https://example.com/wallet', align:'center'},
      {type:'footer', company:'{{company}}', address:'Billing Dept', unsubUrl:'https://example.com/billing'}
    ]},
    enterprise_quote: {cat:'finance', label:'Enterprise Quote', name:'Custom Enterprise Proposal', subj:'Custom Proposal #{{order_id}} for {{company}}', pre:'Dedicated SLAs, custom cluster, and pricing matrix.', blocks:[
      {type:'header', brand:'{{company}} Enterprise', tagline:'Proposal {{order_id}}'},
      {type:'table', caption:'Annual Commercial Quote', headers:'Line Item | Included | Annual Fee', rows:"Dedicated Cluster | 99.99% SLA | $2,400\nPriority Engineering | 24/7 Slack + Phone | Included", striped:true},
      {type:'button', label:'Review & Sign Proposal', url:'https://example.com/quote', align:'center'},
      {type:'footer', company:'{{company}}', address:'Enterprise Sales', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    sla_alert: {cat:'support', label:'SLA / Priority Escalation', name:'Priority SLA Escalation', subj:'[P1 Escalated] Ticket {{order_id}} assigned to Senior Eng', pre:'Response SLA < 15 minutes active.', blocks:[
      {type:'header', brand:'{{company}} NOC', tagline:'Priority Escalation'},
      {type:'statuspill', badge:'P1 ACTIVE', service:'Dedicated Incident Engineer Assigned', summary:'Ticket {{order_id}} escalated cleanly. Live updates posted every 15 mins.', url:'https://example.com/tickets'},
      {type:'footer', company:'{{company}}', address:'Operations Desk', unsubUrl:'https://example.com/status'}
    ]},
    chat_transcript: {cat:'support', label:'Live Chat Transcript', name:'Support Chat Transcript', subj:'Transcript from your {{company}} support chat ({{order_id}})', pre:'Saved copy of today’s conversation.', blocks:[
      {type:'header', brand:'{{company}} Support', tagline:'Chat Log {{order_id}}'},
      {type:'faq', title:'Conversation Summary', faqs:"Sakib ({{name}}) | How do I verify SMTP STARTTLS?\nAgent | Run Diagnostics in DevTools -> Mail -> Connections!"},
      {type:'signature', greeting:'Always here to help,', author:'Nadia Islam', role:'Senior Support Engineer', email:'support@example.com'},
      {type:'footer', company:'{{company}}', address:'Customer Support', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    webinar_reminder: {cat:'events', label:'Webinar in 1 Hour', name:'Starting in 1 Hour Reminder', subj:'Starting in 60 mins: Join {{company}} Live!', pre:'Direct join link inside — we start at 8:00 PM.', blocks:[
      {type:'header', brand:'{{company}} Live', tagline:'1-Hour Reminder'},
      {type:'countdown', title:'GOING LIVE IN', days:'00', hours:'01', mins:'00', url:'https://example.com/join', ctaLabel:'Enter Live Room'},
      {type:'footer', company:'{{company}}', address:'Events Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    certificate: {cat:'events', label:'Certificate Awarded', name:'Course Completion Certificate', subj:'Congratulations {{name}}! Your {{company}} Certificate is ready', pre:'Download verified PDF or share to LinkedIn.', blocks:[
      {type:'header', brand:'{{company}} Academy', tagline:'Official Credential'},
      {type:'hero', title:'Certificate Awarded!', subtitle:'Awarded to {{name}} for mastering Full-Stack Engineering.', bg:'#059669'},
      {type:'filecard', title:'Verified_Certificate_{{order_id}}.pdf', meta:'Credential ID: CERT-{{otp}} · Shareable PDF', btnLabel:'Download Certificate', url:'https://example.com/cert.pdf'},
      {type:'footer', company:'{{company}}', address:'Registrar Office', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    assignment_graded: {cat:'events', label:'Exam / Grade Posted', name:'Assignment Score Posted', subj:'New Grade: 96/100 on Module 4 Project', pre:'Instructor comments and rubric breakdown.', blocks:[
      {type:'header', brand:'{{company}} Campus', tagline:'Assessment Feedback'},
      {type:'stats', m1Val:'96%', m1Lbl:'Final Score', m2Val:'A+', m2Lbl:'Grade', m3Val:'30/30', m3Lbl:'Bonus Points'},
      {type:'quote', quote:'Exceptionally clean architecture and test coverage!', author:'Prof. Hasan Mahmud'},
      {type:'footer', company:'{{company}}', address:'Academic Office', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    travel_booking: {cat:'events', label:'Hotel / Travel Pass', name:'Booking Itinerary & Pass', subj:'Booking Confirmed: {{order_id}} · Check-in Pass Inside', pre:'Address, QR pass code, and map directions.', blocks:[
      {type:'header', brand:'{{company}} Travel', tagline:'Itinerary {{order_id}}'},
      {type:'ticket', event:'Grand Lake Hotel · Deluxe Suite', holder:'{{name}}', passCode:'BK-{{otp}}', seat:'2 Nights · Breakfast Included', dateText:'Check-in 2:00 PM', url:'https://example.com/booking'},
      {type:'mapcard', title:'Hotel Location & Map', address:'Gulshan Avenue, Dhaka', mapImg:'https://placehold.co/560x160/0f172a/38bdf8?text=Hotel+Directions+Map', mapUrl:'https://maps.google.com', btnLabel:'Open Directions'},
      {type:'footer', company:'{{company}}', address:'Concierge Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    job_applied: {cat:'hr', label:'Job App Received', name:'Application Received', subj:'We received your application at {{company}}, {{name}}!', pre:'Our hiring team will review within 3 business days.', blocks:[
      {type:'header', brand:'{{company}} Careers', tagline:'Talent Team'},
      {type:'text', heading:'Thank you for applying, {{name}}!', body:'We received your resume for Senior Full-Stack Engineer and will follow up shortly.'},
      {type:'timeline', title:'Hiring Process Stages', steps:"1. Application Review (Now)\n2. Technical Pair Session\n3. Team Meet & Offer"},
      {type:'footer', company:'{{company}}', address:'People Operations', unsubUrl:'https://example.com/careers'}
    ]},
    interview_invite: {cat:'hr', label:'Interview Invite', name:'Interview Schedule Invite', subj:'Interview Invitation from {{company}} — Pick Your Slot', pre:'Book your 45-minute technical call.', blocks:[
      {type:'header', brand:'{{company}} Recruiting', tagline:'Interview Invite'},
      {type:'avatarcard', name:'Tanvir Ahmed', title:'VP of Engineering · Hiring Manager', bio:'Looking forward to discussing system architecture and live projects with you.', src:'https://placehold.co/80x80/0284c7/ffffff?text=TA', profileUrl:'https://example.com/interviewer'},
      {type:'button', label:'Choose Interview Time', url:'https://example.com/schedule', align:'center'},
      {type:'footer', company:'{{company}}', address:'Talent Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    offer_letter: {cat:'hr', label:'Job Offer Letter', name:'Official Offer Package', subj:'Official Job Offer from {{company}} — Welcome Aboard!', pre:'Compensation table & signable offer PDF inside.', blocks:[
      {type:'header', brand:'{{company}} People', tagline:'Offer Package'},
      {type:'hero', title:'Welcome to {{company}}, {{name}}!', subtitle:'We are thrilled to extend our formal offer to join the core team.', bg:'#0284c7'},
      {type:'table', caption:'Compensation Summary', headers:'Component | Details', rows:"Base Salary | Competitive Annual\nEquity Options | 4-Year Vesting\nStart Date | Next Monday", striped:true},
      {type:'button', label:'Sign Offer Document', url:'https://example.com/offer', align:'center'},
      {type:'footer', company:'{{company}}', address:'HR Department', unsubUrl:'https://example.com/hr'}
    ]},
    new_hire_day1: {cat:'hr', label:'New Hire Day-1 Guide', name:'Day-1 Onboarding Kit', subj:'Your Day-1 guide & tools checklist at {{company}}', pre:'Everything you need for a smooth first week.', blocks:[
      {type:'header', brand:'{{company}} Team', tagline:'First Week Guide'},
      {type:'list', title:'Day-1 Setup Steps', listType:'number', items:"Sign into corporate SSO using your invite email\nJoin #welcome & #engineering channels\nBook 15m coffee chat with your onboarding buddy"},
      {type:'footer', company:'{{company}}', address:'Workplace Team', unsubUrl:'https://example.com/hr'}
    ]},
    client_milestone: {cat:'hr', label:'Client Project Update', name:'Project Milestone Approved', subj:'Milestone #2 Delivered — {{company}} Client Update', pre:'Review deliverables, preview links, and next sprint.', blocks:[
      {type:'header', brand:'{{company}} Agency', tagline:'Project Progress'},
      {type:'progress', title:'Project Completion', percent:'65', statusText:'Sprint 2 QA signed off · Sprint 3 starts Monday', ctaLabel:'Inspect Staging Build', url:'https://example.com/staging'},
      {type:'signature', greeting:'Best regards,', author:'Sakib Rahman', role:'Lead Project Architect', email:'projects@example.com'},
      {type:'footer', company:'{{company}}', address:'Client Services', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    agency_report: {cat:'hr', label:'Monthly Client KPI', name:'Monthly Agency Performance', subj:'Monthly Growth Report for {{company}}', pre:'Traffic, conversions, and ROI highlights.', blocks:[
      {type:'header', brand:'{{company}} Digital', tagline:'Monthly Client Report'},
      {type:'stats', m1Val:'+42%', m1Lbl:'Organic Traffic', m2Val:'3.9%', m2Lbl:'Conversion Rate', m3Val:'4.8x', m3Lbl:'Campaign ROAS'},
      {type:'button', label:'Open Live Data Studio', url:'https://example.com/report', align:'center'},
      {type:'footer', company:'{{company}}', address:'Growth Partners', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    food_delivery: {cat:'realty', label:'Food Order Status', name:'Hot Meal Order Tracking', subj:'Your order {{order_id}} is being prepared!', pre:'Estimated arrival in 28 minutes.', blocks:[
      {type:'header', brand:'{{company}} Eats', tagline:'Kitchen Live Status'},
      {type:'cartitem', title:'Chef Special Biryani & Kebab Platter', sku:'Spicy Level: Medium', qty:'2', price:'$18.50', src:'https://placehold.co/90x90/dc2626/ffffff?text=Meal', url:'https://example.com/order', btnLabel:'Track Rider'},
      {type:'timeline', title:'Kitchen Timeline', steps:"Confirmed by Restaurant\nCooking Fresh Now (Est. 12 mins)\nRider Assigned for Drop-off"},
      {type:'footer', company:'{{company}}', address:'Food Delivery Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    ride_receipt: {cat:'realty', label:'Ride / Trip Receipt', name:'Ride Fare Summary Receipt', subj:'Your Thursday trip receipt ({{order_id}})', pre:'Distance, fare breakdown, and driver rating.', blocks:[
      {type:'header', brand:'{{company}} Ride', tagline:'Trip Receipt'},
      {type:'table', caption:'Fare Breakdown', headers:'Item | Amount', rows:"Base Fare | $2.50\nDistance (6.2 km) | $4.80\nPromo Discount | -$1.00\nTotal Paid | $6.30", striped:true},
      {type:'rating', title:'How was your driver today?', subtitle:'Rate your ride cleanliness and route:', baseUrl:'https://example.com/rate'},
      {type:'footer', company:'{{company}}', address:'Mobility Billing', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    property_viewing: {cat:'realty', label:'Property Viewing', name:'Apartment Tour Confirmed', subj:'Tour Confirmed: Lakeside Residence ({{order_id}})', pre:'Agent phone, map pin, and check-in note.', blocks:[
      {type:'header', brand:'{{company}} Realty', tagline:'Private Property Tour'},
      {type:'split', title:'Lakeside Modern Apartment · 1,650 sqft', body:'3 Bed · South Facing · Viewing confirmed tomorrow at 4:00 PM.', ctaLabel:'Confirm Arrival', ctaUrl:'https://example.com/tour', src:'https://placehold.co/260x180/0284c7/ffffff?text=Apartment', mediaSide:'left'},
      {type:'mapcard', title:'Property Directions', address:'Plot 18, Road 11, Banani, Dhaka', mapImg:'https://placehold.co/560x160/0f172a/38bdf8?text=Property+Map+Pin', mapUrl:'https://maps.google.com', btnLabel:'Navigate with Maps'},
      {type:'footer', company:'{{company}}', address:'Real Estate Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    rent_invoice: {cat:'realty', label:'Rent / Utility Bill', name:'Monthly Rent & Utility Statement', subj:'Monthly Rent Statement ({{order_id}}) — Due 5th', pre:'Clean invoice summary with 1-click payment.', blocks:[
      {type:'header', brand:'{{company}} Properties', tagline:'Monthly Statement'},
      {type:'invoice', orderId:'{{order_id}}', item:'Unit 4B Rent + Service Charge', amount:'$650.00', total:'$650.00'},
      {type:'button', label:'Pay Rent Online', url:'https://example.com/pay', align:'center'},
      {type:'footer', company:'{{company}}', address:'Property Management', unsubUrl:'https://example.com/billing'}
    ]},
    flight_checkin: {cat:'realty', label:'Flight Check-In', name:'Online Flight Check-In Open', subj:'Check-in now open for Flight BG-202 ({{order_id}})', pre:'Pick your seat & download mobile boarding pass.', blocks:[
      {type:'header', brand:'{{company}} Air', tagline:'Check-In Open'},
      {type:'ticket', event:'DAC -> DXB · Flight BG-202', holder:'{{name}}', passCode:'GATE-{{otp}}', seat:'Window 14A · Economy Plus', dateText:'Boarding 09:45 AM', url:'https://example.com/checkin'},
      {type:'footer', company:'{{company}}', address:'Passenger Services', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    club_renewal: {cat:'realty', label:'Membership Card', name:'VIP Club Membership Renewed', subj:'Your {{company}} Gold Card is active for 2026!', pre:'Unlock lounge perks, fitness & partner discounts.', blocks:[
      {type:'header', brand:'{{company}} Club', tagline:'Gold Member Card'},
      {type:'badges', title:'Unlocked Member Perks', tags:'Airport Lounge, Free Guest Pass, Priority Booking, Zero Fees'},
      {type:'appstore', heading:'Show Digital Card in App', subtitle:'Add your membership card to Apple Wallet or Android.', iosUrl:'https://apps.apple.com', androidUrl:'https://play.google.com'},
      {type:'footer', company:'{{company}}', address:'Member Services', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    year_in_review: {cat:'marketing', label:'Year in Review', name:'Annual Usage Wrapped', subj:'Your 2026 Year in Review with {{company}}!', pre:'Look at everything your team shipped this year.', blocks:[
      {type:'header', brand:'{{company}} Wrapped', tagline:'2026 Highlights'},
      {type:'hero', title:'What a Year, {{name}}!', subtitle:'Here are your standout milestones across 2026.', bg:'#7c3aed'},
      {type:'stats', m1Val:'1.2M', m1Lbl:'Emails Sent', m2Val:'99.9%', m2Lbl:'Uptime', m3Val:'Top 5%', m3Lbl:'Speed Rank'},
      {type:'footer', company:'{{company}}', address:'Community Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    referral_program: {cat:'marketing', label:'Referral Reward', name:'Refer-a-Friend Bonus', subj:'Give $20, Get $20 when friends join {{company}}', pre:'Share your personal invite code below.', blocks:[
      {type:'header', brand:'{{company}} Rewards', tagline:'Referral Bonus'},
      {type:'referral', heading:'Earn $20 Credit for Every Referral', body:'Friends get $20 off their first month, and you earn $20 credit automatically.', code:'SHARE-{{otp}}', btnLabel:'Invite Friends Now', url:'https://example.com/refer'},
      {type:'footer', company:'{{company}}', address:'Rewards Desk', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    case_study: {cat:'marketing', label:'Case Study Story', name:'Customer Success Story', subj:'How TechBD scaled 10x using {{company}}', pre:'Architecture insights and verified benchmark numbers.', blocks:[
      {type:'header', brand:'{{company}} Stories', tagline:'Customer Spotlight'},
      {type:'quote', quote:'Switching to {{company}} saved 18 hours per week in DevOps & mail delivery tuning.', author:'Rashed Hasan, VP TechBD'},
      {type:'button', label:'Read Full Case Study', url:'https://example.com/story', align:'center'},
      {type:'footer', company:'{{company}}', address:'Editorial Team', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    holiday_gift: {cat:'marketing', label:'Holiday Gift & Promo', name:'Festive Greeting + Gift Code', subj:'Wishing you joy & a special gift from {{company}}!', pre:'Redeem your holiday gift voucher inside.', blocks:[
      {type:'header', brand:'{{company}}', tagline:'Warm Season Greetings'},
      {type:'hero', title:'Happy Holidays, {{name}}!', subtitle:'Thank you for building alongside us all year long.', bg:'#dc2626'},
      {type:'coupon', code:'GIFT2026', note:'Flat 30% holiday thank-you discount on any upgrade.'},
      {type:'footer', company:'{{company}}', address:'With Gratitude', unsubUrl:'https://example.com/unsubscribe'}
    ]},
    gdpr_export: {cat:'system', label:'GDPR Data Notice', name:'GDPR Compliance Export', subj:'Personal Data Request Fulfilled — {{company}}', pre:'Download your complete compliance package.', blocks:[
      {type:'header', brand:'{{company}} Privacy', tagline:'GDPR / Data Protection'},
      {type:'filecard', title:'gdpr_package_{{order_id}}.zip', meta:'Encrypted Personal Data Export', btnLabel:'Download Package', url:'https://example.com/gdpr.zip'},
      {type:'footer', company:'{{company}}', address:'Data Protection Officer', unsubUrl:'https://example.com/privacy'}
    ]},
    privacy_update: {cat:'system', label:'Policy / ToS Update', name:'Terms & Privacy Update', subj:'Updates to our Terms of Service & Privacy Policy', pre:'Plain-English summary of what changed.', blocks:[
      {type:'header', brand:'{{company}} Legal', tagline:'Policy Update'},
      {type:'list', title:'What Changed (Plain English)', listType:'bullet', items:"Clarified zero third-party data selling guarantee\nUpdated EU/APAC regional server compliance\nSimplified 1-click data deletion controls"},
      {type:'button', label:'Read Full Policy', url:'https://example.com/terms', align:'center'},
      {type:'footer', company:'{{company}}', address:'Legal Team', unsubUrl:'https://example.com/privacy'}
    ]},
    ssl_expiry: {cat:'system', label:'SSL / Domain Expiring', name:'SSL Renewal Warning', subj:'[Urgent] SSL Certificate renews soon for {{company}}', pre:'Verify DNS validation records before expiry.', blocks:[
      {type:'header', brand:'{{company}} Infra', tagline:'Certificate Monitor'},
      {type:'notice', tone:'warn', text:'TLS Certificate expires in 7 days — verify ACME DNS CNAME record.'},
      {type:'button', label:'Renew Certificate', url:'https://example.com/ssl', align:'center'},
      {type:'footer', company:'{{company}}', address:'Domain Ops', unsubUrl:'https://example.com/alerts'}
    ]},
    backup_digest: {cat:'system', label:'Backup Digest', name:'Automated Nightly Backup OK', subj:'Nightly Database Backup Verified ({{order_id}})', pre:'Checksum validated and synced off-site.', blocks:[
      {type:'header', brand:'{{company}} Backups', tagline:'Daily Verification'},
      {type:'statuspill', badge:'VERIFIED', service:'SQLite + SQL Dump Snapshot Complete', summary:'Size: 48.2 MB · Checksum SHA-256 valid · Stored across encrypted vault.', url:'https://example.com/backups'},
      {type:'footer', company:'{{company}}', address:'Automated Infrastructure', unsubUrl:'https://example.com/alerts'}
    ]}
  };
  var activePresetKey = 'welcome';

  function renderPresetCatalog(){
    var box = document.getElementById('phem-preset-list');
    var cnt = document.getElementById('phem-preset-count');
    if (!box) return;
    var cat = val('phem-preset-cat') || 'all';
    var q = (val('phem-preset-search') || '').trim().toLowerCase();
    var keys = Object.keys(PRESET_CATALOG).filter(function(k){
      var p = PRESET_CATALOG[k];
      if (cat !== 'all' && p.cat !== cat) return false;
      if (!q) return true;
      return k.indexOf(q) >= 0 || p.label.toLowerCase().indexOf(q) >= 0 || p.name.toLowerCase().indexOf(q) >= 0 || p.cat.indexOf(q) >= 0;
    });
    if (cnt) cnt.textContent = String(keys.length);
    if (!keys.length) {
      box.innerHTML = '<div class="phem-muted" style="grid-column:1/-1;padding:6px">No preset matches filter.</div>';
      return;
    }
    box.innerHTML = keys.map(function(k){
      var p = PRESET_CATALOG[k];
      return '<button type="button" class="phem-preset-item'+(k===activePresetKey?' active':'')+'" onclick="PHEMStudio.loadPreset(\''+esc(k)+'\')">'
        + '<small>'+esc(p.cat)+'</small>'
        + '<span>'+esc(p.label)+'</span>'
        + '</button>';
    }).join('');
  }

  window.PHEMStudio = {
    boot: function(){
      if (!booted) {
        booted = true;
        renderPalette();
        renderPresetCatalog();
        this.loadPreset('welcome');
        this.setCanvasMode('stage');
      }
      this.refresh();
    },
    filterPresets: function(){ renderPresetCatalog(); },
    filterPalette: function(){ renderPalette(); },
    refresh: function(){
      post('phem_overview').then(hydrateProfiles).catch(function(){ banner('Mail overview request failed.', true); });
    },
    switchTab: function(id, btn){
      document.querySelectorAll('#phem-studio .phem-tab').forEach(function(b){ b.classList.remove('active'); });
      document.querySelectorAll('#phem-studio .phem-subpane').forEach(function(p){ p.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      var pane = document.getElementById('phem-sub-' + id);
      if (pane) pane.classList.add('active');
    },
    togglePw: function(id){ var e = document.getElementById(id); if (e) e.type = e.type === 'password' ? 'text' : 'password'; },
    applyProviderPreset: function(name){
      var map = {
        gmail:   {sh:'smtp.gmail.com',sp:587,ss:'tls',ih:'imap.gmail.com',ip:993,is:'/ssl',ph:'pop.gmail.com',pp:995,ps:'/pop3/ssl'},
        outlook: {sh:'smtp.office365.com',sp:587,ss:'tls',ih:'outlook.office365.com',ip:993,is:'/ssl',ph:'outlook.office365.com',pp:995,ps:'/pop3/ssl'},
        cpanel:  {sh:'mail.yourdomain.com',sp:465,ss:'ssl',ih:'mail.yourdomain.com',ip:993,is:'/ssl',ph:'mail.yourdomain.com',pp:995,ps:'/pop3/ssl'},
        zoho:    {sh:'smtp.zoho.com',sp:587,ss:'tls',ih:'imap.zoho.com',ip:993,is:'/ssl',ph:'pop.zoho.com',pp:995,ps:'/pop3/ssl'},
        mailgun: {sh:'smtp.mailgun.org',sp:587,ss:'tls',ih:'',ip:993,is:'/ssl',ph:'',pp:995,ps:'/pop3/ssl'},
        mailpit: {sh:'127.0.0.1',sp:1025,ss:'none',ih:'127.0.0.1',ip:1143,is:'/notls',ph:'127.0.0.1',pp:1110,ps:'/pop3/notls'}
      };
      var m = map[name]; if (!m) return;
      setVal('phem-smtp-host', m.sh); setVal('phem-smtp-port', m.sp); setVal('phem-smtp-secure', m.ss);
      if (m.ih) { setVal('phem-imap-host', m.ih); setVal('phem-imap-port', m.ip); setVal('phem-imap-secure', m.is); }
      if (m.ph) { setVal('phem-pop-host', m.ph); setVal('phem-pop-port', m.pp); setVal('phem-pop-secure', m.ps); }
      banner('Preset applied (' + name + '). Enter credentials and Save All Profiles.');
    },
    saveProfiles: function(){
      post('phem_save_profile', {profiles_json: JSON.stringify(collectProfiles())}).then(function(d){
        hydrateProfiles(d);
        banner(d.ok ? d.message : (d.error || 'Save failed'), !d.ok);
      });
    },
    testConn: function(proto){
      var st = document.getElementById('phem-conn-status');
      var logEl = document.getElementById('phem-conn-log');
      var stepsEl = document.getElementById('phem-conn-steps');
      if (st) { st.textContent = 'Testing...'; st.className = 'phem-pill warn'; }
      if (logEl) logEl.textContent = 'Running ' + proto.toUpperCase() + ' socket diagnostics...';
      post('phem_test_connection', {protocol: proto, profiles_json: JSON.stringify(collectProfiles())}).then(function(d){
        if (st) {
          st.textContent = d.ok ? ('CONNECTED (' + (d.duration_ms||0) + 'ms)') : 'FAILED';
          st.className = 'phem-pill ' + (d.ok ? 'ok' : 'bad');
        }
        if (stepsEl) {
          stepsEl.innerHTML = (d.steps || []).map(function(s){
            return '<span class="phem-pill '+(s.ok?'ok':'bad')+'" title="'+esc(s.detail)+'">'+(s.ok?'&#10004; ':'&#10008; ')+esc(s.step)+': '+esc(s.detail)+'</span>';
          }).join('');
        }
        if (logEl) logEl.textContent = (d.transcript || []).join('\n') || (d.error || 'No transcript.');
        banner(d.ok ? (proto.toUpperCase() + ' connection succeeded.') : (d.error || 'Connection failed'), !d.ok);
      });
    },
    readAttachment: function(inp){
      attachments = [];
      var info = document.getElementById('phem-att-info');
      var f = inp && inp.files && inp.files[0];
      if (!f) { if (info) info.textContent = ''; return; }
      if (f.size > 2097152) { banner('Attachment max 2MB in DevTools test sender.', true); inp.value = ''; return; }
      var r = new FileReader();
      r.onload = function(){
        var res = String(r.result || '');
        var b64 = res.indexOf(',') >= 0 ? res.split(',')[1] : res;
        attachments = [{name: f.name, mime: f.type || 'application/octet-stream', base64: b64}];
        if (info) info.textContent = f.name + ' (' + Math.round(f.size/1024) + ' KB)';
      };
      r.readAsDataURL(f);
    },
    clearCompose: function(){
      setVal('phem-send-to',''); setVal('phem-send-cc',''); setVal('phem-send-bcc','');
      setVal('phem-send-replyto',''); attachments = [];
      var fi = document.getElementById('phem-send-file'); if (fi) fi.value = '';
      var ai = document.getElementById('phem-att-info'); if (ai) ai.textContent = '';
    },
    sendMail: function(){
      var btn = document.getElementById('phem-send-btn');
      var badge = document.getElementById('phem-send-badge');
      var logEl = document.getElementById('phem-send-log');
      if (btn) btn.disabled = true;
      if (badge) { badge.textContent = 'Sending...'; badge.className = 'phem-pill warn'; }
      var isHtml = Boolean(document.getElementById('phem-send-html') && document.getElementById('phem-send-html').checked);
      post('phem_send_mail', {
        profiles_json: JSON.stringify(collectProfiles()),
        from_email: val('phem-send-from'),
        from_name: val('phem-send-name'),
        to: val('phem-send-to'),
        cc: val('phem-send-cc'),
        bcc: val('phem-send-bcc'),
        reply_to: val('phem-send-replyto'),
        subject: val('phem-send-subject'),
        body: val('phem-send-body'),
        send_mode: val('phem-send-mode'),
        is_html: isHtml ? 1 : 0,
        attachments_json: JSON.stringify(attachments)
      }).then(function(d){
        if (badge) {
          badge.textContent = d.ok ? (d.queued ? 'QUEUED' : ('SENT (' + (d.duration_ms||0) + 'ms)')) : 'FAILED';
          badge.className = 'phem-pill ' + (d.ok ? 'ok' : 'bad');
        }
        if (logEl) {
          var lines = ['=== STATUS: ' + (d.ok ? 'OK' : 'ERROR') + ' — ' + (d.message || d.error || '') + ' ==='];
          if (Array.isArray(d.data)) lines = lines.concat(d.data);
          logEl.textContent = lines.join('\n');
        }
        banner(d.message || d.error || 'Done', !d.ok);
      }).finally(function(){ if (btn) btn.disabled = false; });
    },
    copyConsole: function(id){
      var el = document.getElementById(id);
      if (el && navigator.clipboard) navigator.clipboard.writeText(el.textContent || '');
      banner('Debug text copied to clipboard.');
    },
    toggleInboxLog: function(){
      var el = document.getElementById('phem-inbox-log');
      if (el) el.style.display = el.style.display === 'none' ? 'block' : 'none';
    },
    fetchInbox: function(){
      var listEl = document.getElementById('phem-inbox-list');
      var logEl = document.getElementById('phem-inbox-log');
      if (listEl) listEl.innerHTML = '<div class="phem-muted">Fetching messages...</div>';
      post('phem_fetch_mail', {
        protocol: val('phem-in-proto'),
        folder: val('phem-in-folder') || 'INBOX',
        filter: val('phem-in-filter') || 'ALL',
        query: val('phem-in-query'),
        limit: val('phem-in-limit') || 20,
        profiles_json: JSON.stringify(collectProfiles())
      }).then(function(d){
        if (logEl) logEl.textContent = (d.log || []).join('\n') || (d.error || '');
        if (!d.ok) {
          if (listEl) listEl.innerHTML = '<div class="phem-muted">'+esc(d.error || 'Fetch failed')+'</div>';
          banner(d.error || 'Mailbox fetch failed.', true);
          return;
        }
        inboxMessages = d.messages || [];
        if (!inboxMessages.length) {
          if (listEl) listEl.innerHTML = '<div class="phem-muted">0 messages matched filter in '+esc(d.folder)+'.</div>';
          banner('Connected — 0 messages matched.');
          return;
        }
        listEl.innerHTML = inboxMessages.map(function(m, i){
          return '<div class="phem-mail-item" onclick="PHEMStudio.openMail('+i+',this)">'
            + '<div style="font-weight:700;font-size:12.5px">'+esc(m.subject || '(No Subject)')+'</div>'
            + '<div class="phem-muted">'+esc(m.from || '')+'</div>'
            + '<div class="phem-muted" style="font-size:11px">'+esc(m.date || '')+'</div>'
            + '</div>';
        }).join('');
        PHEMStudio.openMail(0, listEl.querySelector('.phem-mail-item'));
        banner('Loaded ' + inboxMessages.length + ' message(s).');
      });
    },
    openMail: function(idx, rowEl){
      selectedMsg = inboxMessages[idx] || null;
      document.querySelectorAll('#phem-inbox-list .phem-mail-item').forEach(function(r){ r.classList.remove('active'); });
      if (rowEl) rowEl.classList.add('active');
      if (!selectedMsg) return;
      document.getElementById('phem-rd-subj').textContent = selectedMsg.subject || '(No Subject)';
      document.getElementById('phem-rd-meta').textContent = 'From: ' + (selectedMsg.from||'') + (selectedMsg.to ? ' · To: ' + selectedMsg.to : '') + (selectedMsg.date ? ' · ' + selectedMsg.date : '');
      this.renderReaderBody();
    },
    setReaderMode: function(mode, btn){
      readerMode = mode;
      document.querySelectorAll('#phem-inbox-reader .phem-btn').forEach(function(b){ b.classList.remove('active'); });
      if (btn) btn.classList.add('active');
      this.renderReaderBody();
    },
    renderReaderBody: function(){
      var frame = document.getElementById('phem-rd-frame');
      var pre = document.getElementById('phem-rd-text');
      if (!selectedMsg || !frame || !pre) return;
      if (readerMode === 'html' && (selectedMsg.html || /<[a-z]+/i.test(selectedMsg.message||''))) {
        frame.style.display = 'block';
        pre.style.display = 'none';
        var mailHtml = selectedMsg.html || selectedMsg.message || '';
        try {
          var fd = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document);
          if (fd) { fd.open(); fd.write(mailHtml); fd.close(); } else { frame.srcdoc = mailHtml; }
        } catch(_) { frame.srcdoc = mailHtml; }
      } else {
        frame.style.display = 'none';
        pre.style.display = 'block';
        pre.textContent = readerMode === 'raw' ? (selectedMsg.headers || '') : (selectedMsg.text || selectedMsg.message || '');
      }
    },
    loadPreset: function(name){
      showRawHtml = false; customRawHtml = '';
      var p = PRESET_CATALOG[name] || PRESET_CATALOG.welcome;
      activePresetKey = PRESET_CATALOG[name] ? name : 'welcome';
      setVal('phem-tpl-name', p.name);
      setVal('phem-tpl-subj', p.subj);
      setVal('phem-tpl-pre', p.pre);
      blocks = p.blocks.map(function(x){ return Object.assign({}, x); });
      activeBlockIdx = 0;
      renderPresetCatalog();
      this.renderBuilder();
    },
    moveBlock: function(idx, delta){
      if (!blocks.length) return;
      var tgt = Math.max(0, Math.min(blocks.length - 1, idx + delta));
      if (tgt === idx) return;
      var item = blocks.splice(idx, 1)[0];
      blocks.splice(tgt, 0, item);
      activeBlockIdx = tgt;
      this.renderBuilder();
    },
    dupBlock: function(idx){
      if (!blocks[idx]) return;
      blocks.splice(idx + 1, 0, Object.assign({}, blocks[idx]));
      activeBlockIdx = idx + 1;
      this.renderBuilder();
    },
    delBlock: function(idx){
      blocks.splice(idx, 1);
      if (activeBlockIdx >= blocks.length) activeBlockIdx = Math.max(0, blocks.length - 1);
      this.renderBuilder();
    },
    setCanvasMode: function(mode){
      canvasMode = (mode === 'list' || mode === 'raw') ? mode : 'stage';
      studioPane = 'edit';
      showRawHtml = (canvasMode === 'raw');
      var st = document.getElementById('phem-visual-stage');
      var cv = document.getElementById('phem-canvas-blocks');
      var ta = document.getElementById('phem-raw-html');
      if (showRawHtml && !customRawHtml) customRawHtml = compileHtml(false);
      if (st) st.style.display = canvasMode === 'stage' ? 'flex' : 'none';
      if (cv) cv.style.display = canvasMode === 'list' ? 'flex' : 'none';
      if (ta) {
        ta.style.display = canvasMode === 'raw' ? 'block' : 'none';
        if (canvasMode === 'raw') ta.value = customRawHtml;
      }
      if (canvasMode === 'stage') renderVisualStage();
      if (canvasMode === 'list') renderCanvas();
      this.syncPaneUi();
      this.renderPreviewOnly();
    },
    syncPaneUi: function(){
      var split = document.getElementById('phem-studio-split');
      if (split) {
        split.classList.toggle('view-edit', studioPane === 'edit');
        split.classList.toggle('view-preview', studioPane === 'preview');
      }
      var bSt = document.getElementById('phem-mode-stage');
      var bLs = document.getElementById('phem-mode-list');
      var bRw = document.getElementById('phem-mode-raw');
      if (bSt) bSt.classList.toggle('active', studioPane === 'edit' && canvasMode === 'stage');
      if (bLs) bLs.classList.toggle('active', studioPane === 'edit' && canvasMode === 'list');
      if (bRw) bRw.classList.toggle('active', studioPane === 'edit' && canvasMode === 'raw');
      document.querySelectorAll('#phem-studio-main-card > .phem-studio-unified-hd [data-dev]').forEach(function(b){
        b.classList.toggle('active', studioPane === 'preview' && b.dataset.dev === previewDevice);
      });
      document.querySelectorAll('.phem-fs-only-bar [data-dev]').forEach(function(b){
        b.classList.toggle('active', b.dataset.dev === previewDevice);
      });
      var bd = document.getElementById('phem-preview-mode-badge');
      var fsBd = document.getElementById('phem-fs-mode-badge');
      var devLbl = previewDevice === 'mobile' ? 'Mobile 375px' : (previewDevice === 'app' ? 'Mail App' : 'Desktop');
      var editLbl = canvasMode === 'list' ? 'Block List' : (canvasMode === 'raw' ? 'HTML Source' : 'Visual Stage');
      if (bd) bd.textContent = studioPane === 'preview' ? ('Preview · ' + devLbl) : ('Edit · ' + editLbl);
      if (fsBd) fsBd.textContent = devLbl;
    },
    setInspectorTab: function(tab){
      inspectorTab = {content:1, box:1, style:1, media:1, css:1}[tab] ? tab : 'content';
      renderInspector();
    },
    injectCssPreset: function(kind){
      var map = {
        mobile: "@media only screen and (max-width:600px){ table{width:100%!important;} td{padding:14px!important;} }",
        dark: "@media (prefers-color-scheme:dark){ body{background:#0b1220!important;} }",
        hover: "a{transition:opacity .18s ease;} a:hover{opacity:.86!important;}",
        card: ".card-highlight{border:2px solid #0284c7!important;border-radius:10px!important;box-shadow:0 6px 18px rgba(2,132,199,.15)!important;}"
      };
      var rule = map[kind] || '';
      if (!rule) return;
      globalCustomCss = (globalCustomCss ? (globalCustomCss + "\n") : '') + rule;
      var box = document.getElementById('phem-global-css-box');
      if (box) box.value = globalCustomCss;
      customRawHtml = '';
      this.renderPreviewOnly();
      banner('Injected ' + kind + ' CSS preset.');
    },
    insertHtmlSnippet: function(tag){
      var b = blocks[activeBlockIdx]; if (!b || b.type !== 'htmltag') return;
      var map = {
        div: '<div style="padding:12px;border:1px solid #e2e8f0;border-radius:8px;background:#ffffff;">Box content</div>',
        h2: '<h2 style="margin:0 0 6px;font-size:18px;color:#0f172a;">Section Heading</h2>',
        p: '<p style="margin:0 0 8px;font-size:13.5px;color:#334155;line-height:1.55;">Write paragraph content here.</p>',
        ul: '<ul style="margin:6px 0;padding-left:20px;color:#334155;font-size:13px;"><li>First item</li><li>Second item</li></ul>',
        ol: '<ol style="margin:6px 0;padding-left:20px;color:#334155;font-size:13px;"><li>Step one</li><li>Step two</li></ol>',
        table: '<table width="100%" cellspacing="0" cellpadding="6" style="border:1px solid #cbd5e1;border-collapse:collapse;font-size:12.5px;"><tr style="background:#f1f5f9;"><th align="left">Item</th><th align="right">Value</th></tr><tr><td style="border-top:1px solid #e2e8f0;">Row 1</td><td align="right" style="border-top:1px solid #e2e8f0;">$25</td></tr></table>',
        badge: '<span style="display:inline-block;padding:3px 10px;border-radius:99px;background:#0284c7;color:#ffffff;font-size:11px;font-weight:700;">NEW BADGE</span>',
        code: '<code style="display:inline-block;padding:2px 7px;border-radius:5px;background:#0f172a;color:#38bdf8;font-family:monospace;font-size:12px;">MYSTACK-2026</code>',
        blockquote: '<blockquote style="margin:8px 0;padding:10px 14px;border-left:4px solid #0284c7;background:#f8fafc;color:#334155;font-style:italic;">Featured customer quote here.</blockquote>',
        img: '<img src="https://placehold.co/540x160/0284c7/ffffff?text=HTML+Image" alt="Visual banner" style="max-width:100%;height:auto;border-radius:8px;display:block;">',
        a: '<a href="https://example.com" style="color:#0284c7;font-weight:700;text-decoration:underline;">Action Link &rarr;</a>',
        hr: '<hr style="border:0;border-top:1px solid #cbd5e1;margin:10px 0;">'
      };
      var snip = map[tag] || '';
      if (!snip) return;
      b.html = (b.html ? (b.html + "\n") : '') + snip;
      customRawHtml = '';
      this.renderBuilder();
    },
    insertToken: function(key, token){
      var b = blocks[activeBlockIdx]; if (!b) return;
      b[key] = (b[key] || '') + (b[key] ? ' ' : '') + token;
      customRawHtml = '';
      this.renderBuilder();
    },
    resetBlockStyle: function(){
      var b = blocks[activeBlockIdx]; if (!b) return;
      ['bg','bg2','gradOn','gradAngle','bgImg','textColor','headingColor','pad','padTop','padRight','padBottom','padLeft','marginTop','marginBottom','offsetX','boxWidth','align','fontFamily','fontSize','fontWeight','lineHeight','letterSpacing','textTransform','radius','borderStyle','borderWidth','borderColor','shadow','btnBg','btnColor','btnRadius','btnFull','customCss','cssClass','cssId'].forEach(function(k){
        if (k !== 'bg' || b.type !== 'hero') delete b[k];
      });
      if (b.type === 'hero') b.bg = val('phem-tpl-accent') || '#0284c7';
      this.renderBuilder();
      banner('Block styles reset.');
    },
    resetThemeStyles: function(){
      setVal('phem-tpl-accent', '#0284c7');
      setVal('phem-tpl-outerbg', '#f1f5f9');
      setVal('phem-tpl-cardbg', '#ffffff');
      setVal('phem-tpl-font', 'Arial,Helvetica,sans-serif');
      setVal('phem-tpl-width', '600');
      setVal('phem-tpl-radius', '10');
      globalCustomCss = '';
      this.renderBuilder();
      banner('Global email theme & custom CSS reset.');
    },
    focusBlock: function(idx){
      if (idx < 0 || idx >= blocks.length) return;
      if (studioPane !== 'edit' || canvasMode === 'raw') this.setCanvasMode(canvasMode === 'raw' ? 'stage' : canvasMode);
      activeBlockIdx = idx;
      renderVisualStage();
      renderCanvas();
      renderInspector();
      var sel = (canvasMode === 'list') ? '#phem-canvas-blocks .phem-cblock[data-idx="'+idx+'"]' : '#phem-visual-stage .phem-st-node[data-idx="'+idx+'"]';
      var row = document.querySelector(sel);
      if (row && row.scrollIntoView) row.scrollIntoView({block:'nearest', behavior:'smooth'});
    },
    fixSpamIssue: function(id){
      var s;
      switch (id) {
        case 'subj_empty':
        case 'subject_empty':
          setVal('phem-tpl-subj', 'Important update from {{company}}, {{name}}');
          break;
        case 'subj_reply':
          setVal('phem-tpl-subj', val('phem-tpl-subj').replace(/^\s*(re|fwd|fw)\s*:\s*/i, ''));
          break;
        case 'subj_caps':
        case 'subject_caps':
          s = val('phem-tpl-subj').toLowerCase().replace(/\b\w/g, function(ch){ return ch.toUpperCase(); });
          setVal('phem-tpl-subj', s);
          break;
        case 'subj_punct':
          setVal('phem-tpl-subj', val('phem-tpl-subj').replace(/!{2,}/g, '!').replace(/\?{2,}/g, '?').replace(/\$\$\$/g, ''));
          break;
        case 'subj_len':
          setVal('phem-tpl-subj', val('phem-tpl-subj').slice(0, 58).trim());
          break;
        case 'pre_empty':
          setVal('phem-tpl-pre', 'Open for important details and quick actions.');
          break;
        case 'http_url':
        case 'http_links':
          blocks.forEach(function(b){
            ['url','src','unsubUrl','website','thumb','imgUrl','imgHref','primaryUrl','secondaryUrl','ctaUrl','leftUrl','rightUrl','leftSrc','rightSrc','bgImg'].forEach(function(k){
              if (b[k] && /^http:\/\//i.test(b[k])) b[k] = 'https://' + b[k].slice(7);
            });
          });
          if (showRawHtml && customRawHtml) {
            customRawHtml = customRawHtml.replace(/\b(href|src)=(["'])http:\/\//gi, '$1=$2https://');
            setVal('phem-raw-html', customRawHtml);
          }
          break;
        case 'img_alt':
          blocks.forEach(function(b){ if (b.type === 'image' && !b.alt) b.alt = 'Email visual banner'; });
          break;
        case 'blk_contrast':
          blocks.forEach(function(b){
            var bgC = b.type === 'button' ? (b.btnBg || val('phem-tpl-accent')) : b.bg;
            if (!bgC) return;
            var lBg = hexLum(bgC);
            if (b.type === 'button') b.btnColor = lBg > 0.5 ? '#0f172a' : '#ffffff';
            else { b.textColor = lBg > 0.5 ? '#1e293b' : '#f8fafc'; b.headingColor = lBg > 0.5 ? '#0f172a' : '#ffffff'; }
          });
          break;
        case 'html_script':
        case 'script_tag':
          if (showRawHtml && customRawHtml) {
            var killRx = new RegExp('<\\s*(?:scr'+'ipt|iframe|object|embed)\\b[\\s\\S]*?(?:<\\/\\s*(?:scr'+'ipt|iframe|object|embed)\\s*>|$)', 'gi');
            customRawHtml = customRawHtml.replace(killRx, '');
            setVal('phem-raw-html', customRawHtml);
          }
          break;
        case 'unsub':
        case 'unsubscribe':
          if (!blocks.some(function(b){ return b.type === 'footer'; })) {
            blocks.push(blockDefaults('footer'));
          }
          break;
      }
      this.renderBuilder();
      banner('Applied automatic fix for: ' + id);
    },
    autoFixAllSafe: function(){
      var ids = lastFixActions.slice();
      var fixed = 0;
      var self = this;
      var safeMap = {subj_empty:1, subj_reply:1, subj_caps:1, subj_punct:1, subj_len:1, pre_empty:1, http_url:1, img_alt:1, blk_contrast:1, html_script:1, unsub:1};
      ids.forEach(function(id){ if (safeMap[id]) { self.fixSpamIssue(id); fixed++; } });
      if (!fixed) banner('All safe rules already look clean!');
      else banner('Auto-fixed ' + fixed + ' deliverability issue(s).');
    },
    toggleRawHtml: function(){ this.setCanvasMode(showRawHtml ? 'stage' : 'raw'); },
    syncFromRawHtml: function(){
      customRawHtml = val('phem-raw-html');
      this.renderPreviewOnly();
    },
    setPreviewDevice: function(dev, btn){
      previewDevice = dev || 'desktop';
      studioPane = 'preview';
      var sh = document.getElementById('phem-mailbox-shell');
      if (sh) {
        sh.classList.toggle('is-mobile', previewDevice === 'mobile');
        sh.classList.toggle('is-app', previewDevice === 'app');
      }
      this.syncPaneUi();
      this.renderPreviewOnly();
      if (typeof requestAnimationFrame === 'function') {
        var self = this;
        requestAnimationFrame(function(){ self.renderPreviewOnly(); });
      }
    },
    toggleMailboxDark: function(){
      mailboxDark = !mailboxDark;
      studioPane = 'preview';
      var sh = document.getElementById('phem-mailbox-shell');
      var btn = document.getElementById('phem-mb-dark-btn');
      var fsBtn = document.getElementById('phem-mb-dark-fs-btn');
      if (sh) sh.classList.toggle('is-dark', mailboxDark);
      if (btn) btn.classList.toggle('active', mailboxDark);
      if (fsBtn) fsBtn.classList.toggle('active', mailboxDark);
      this.syncPaneUi();
      this.renderPreviewOnly();
      if (typeof requestAnimationFrame === 'function') {
        var self = this;
        requestAnimationFrame(function(){ self.renderPreviewOnly(); });
      }
    },
    toggleFullscreen: function(){
      var card = document.getElementById('phem-preview-card');
      var btn = document.getElementById('phem-fs-btn');
      if (!card) return;
      var on = card.classList.toggle('is-fullscreen');
      if (document.body) document.body.classList.toggle('phem-fs-active', on);
      if (on) {
        studioPane = 'preview';
        this.syncPaneUi();
        this.renderPreviewOnly();
        if (typeof requestAnimationFrame === 'function') {
          var self = this;
          requestAnimationFrame(function(){ self.renderPreviewOnly(); });
        }
      }
      if (btn) btn.innerHTML = on ? '&times; Exit Full Screen (Esc)' : '&#9974; Full Screen';
    },
    closeFullscreen: function(){
      var card = document.getElementById('phem-preview-card');
      var btn = document.getElementById('phem-fs-btn');
      if (card) card.classList.remove('is-fullscreen');
      if (document.body) document.body.classList.remove('phem-fs-active');
      if (btn) btn.innerHTML = '&#9974; Full Screen';
      this.syncPaneUi();
    },
    renderPreviewOnly: function(){
      var subj = applyVars(val('phem-tpl-subj'));
      var pre = applyVars(val('phem-tpl-pre'));
      var html = compileHtml(true);
      var fromName = val('phem-smtp-fromname') || 'MyStack';
      var fromEmail = val('phem-smtp-from') || val('phem-smtp-user') || 'noreply@domain.com';
      var setTxt = function(id, t){ var e = document.getElementById(id); if (e) e.textContent = t; };
      setTxt('phem-mb-subj', subj || '(No Subject)');
      setTxt('phem-mb-from', fromName);
      setTxt('phem-mb-from-addr', '<' + fromEmail + '>');
      setTxt('phem-mb-avatar', (fromName[0] || 'M').toUpperCase());
      setTxt('phem-mb-pre', pre || '');
      setTxt('phem-app-from', fromName);
      setTxt('phem-app-subj', subj || '(No Subject)');
      setTxt('phem-app-pre', pre || '');
      paintPreviewFrame(document.getElementById('phem-tpl-frame'), html);
      renderSpamBox(clientSpamChecks(subj, html, pre));
    },
    renderBuilder: function(){
      if (canvasMode === 'stage') renderVisualStage();
      renderCanvas();
      renderInspector();
      this.renderPreviewOnly();
    },
    runServerSpamCheck: function(){
      post('phem_spam_check', {
        subject: applyVars(val('phem-tpl-subj')),
        preheader: applyVars(val('phem-tpl-pre')),
        html: compileHtml(true),
        transactional: document.getElementById('phem-tpl-trans') && document.getElementById('phem-tpl-trans').checked ? 1 : 0
      }).then(function(d){
        renderSpamBox(d);
        var tel = document.getElementById('phem-spam-telemetry');
        if (tel && d.word_count !== undefined) {
          tel.textContent = d.word_count + ' words · ' + (d.image_count||0) + ' imgs · ' + (d.link_count||0) + ' links · ' + (d.size_kb||0) + ' KB (PHP Checked)';
        }
        banner('PHP Spam Analysis: ' + d.score + '/100 (' + d.grade + ')');
      });
    },
    saveCurrentTemplate: function(){
      post('phem_save_template', {
        name: val('phem-tpl-name') || 'Untitled',
        subject: val('phem-tpl-subj'),
        preheader: val('phem-tpl-pre'),
        html: compileHtml(false),
        blocks_json: JSON.stringify(blocks)
      }).then(function(d){
        renderSavedTemplates(d.templates || []);
        banner(d.ok ? ('Template saved: ' + d.name) : (d.error || 'Save failed'), !d.ok);
      });
    },
    sendBuilderToCompose: function(){
      setVal('phem-send-subject', applyVars(val('phem-tpl-subj')));
      setVal('phem-send-body', compileHtml(true));
      var chk = document.getElementById('phem-send-html'); if (chk) chk.checked = true;
      this.switchTab('compose', document.querySelector('[data-sub="compose"]'));
      banner('Template loaded into Compose & Send tab.');
    },
    copyCompiledHtml: function(){
      if (navigator.clipboard) navigator.clipboard.writeText(compileHtml(true));
      banner('Compiled HTML copied to clipboard.');
    },
    copyPhpSnippet: function(){
      var s = "PHEM::smtp(" + JSON.stringify(val('phem-smtp-host')||'smtp.example.com') + ", " + (Number(val('phem-smtp-port'))||587) + ", " + JSON.stringify(val('phem-smtp-secure')||'tls') + ");\n"
        + "PHEM::smtpLogin(" + JSON.stringify(val('phem-smtp-user')||'user@example.com') + ", 'YOUR_PASSWORD');\n"
        + "\$html = " + JSON.stringify(compileHtml(false)) + ";\n"
        + "\$rendered = PHEM::renderTemplate(\$html, ['name' => 'Sakib', 'company' => 'MyStack']);\n"
        + "\$res = PHEM::smtpSend(" + JSON.stringify(val('phem-smtp-from')||'noreply@example.com') + ", " + JSON.stringify(val('phem-smtp-fromname')||'MyStack') + ", 'recipient@example.com', '', '', " + JSON.stringify(val('phem-tpl-subj')) + ", \$rendered);";
      if (navigator.clipboard) navigator.clipboard.writeText(s);
      banner('PHP PHEM::smtpSend() code copied!');
    },
    sendTemplateTest: function(){
      var to = val('phem-tpl-test-to').trim();
      if (!to) { banner('Enter a recipient email to test the template.', true); return; }
      var logEl = document.getElementById('phem-tpl-send-log');
      if (logEl) { logEl.style.display = 'block'; logEl.textContent = 'Sending template test email...'; }
      post('phem_send_mail', {
        profiles_json: JSON.stringify(collectProfiles()),
        from_email: val('phem-smtp-from') || val('phem-smtp-user'),
        from_name: val('phem-smtp-fromname') || 'MyStack',
        to: to,
        subject: applyVars(val('phem-tpl-subj')),
        body: compileHtml(true),
        is_html: 1,
        send_mode: 'sync'
      }).then(function(d){
        if (logEl) logEl.textContent = ['=== ' + (d.message||d.error||'') + ' ==='].concat(d.data || []).join('\n');
        banner(d.message || d.error || 'Template test finished', !d.ok);
      });
    }
  };

  window.addEventListener('keydown', function(e){
    if (e.key === 'Escape') PHEMStudio.closeFullscreen();
  });
  window.addEventListener('phem:open', function(){ PHEMStudio.boot(); });
  if (document.readyState !== 'loading') {
    var p = document.getElementById('pane-mail');
    if (p && p.classList.contains('active')) PHEMStudio.boot();
  }
})();
JS;
        return "<script>\n" . str_replace('__PHEM_EP__', $epJson ?: '""', $js) . "\n</script>";
    }
}

?>
