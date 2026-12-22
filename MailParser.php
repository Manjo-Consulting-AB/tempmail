<?php

declare(strict_types=1);

// Use safe local debug logger to avoid DB/network calls during mail processing
@require_once __DIR__ . '/debug_logger.php';

/**
 * MailParser: centralizes MIME parsing and attachment extraction.
 * Uses ZBateson MailMimeParser. A caller that must not mistake an unavailable
 * library for an empty message asks libraryError() first, and a message the
 * library fails on is reported in `parse_error` / `failed_parts`, with
 * recoverWithoutLibrary() as the fallback.
 *
 * Parsing only. It writes no file and no database row: what it extracts is
 * handed to the Email Storage service, which owns every `stored_emails` and
 * `email_attachments` statement (epic #169). The `saveAttachments()` method
 * this class used to carry was the last direct writer outside that service and
 * was removed in #199, when the audit found it had had no caller since #192-#195.
 */
final class MailParser
{
    private array $config;
    private bool $debug;

    public function __construct(array $config = [], bool $debug = false)
    {
        $this->config = $config;
        $this->debug = $debug;
    }

    /**
     * Parse a raw RFC822 message string and extract attachments + basic metadata.
     *
     * @return array{subject: ?string, from: ?string, to: ?string, message_id: ?string, body_text: ?string, body_html: ?string, attachments: array<int, array{filename: string, data: string, mime_type: ?string, content_id: ?string}>, parse_error: ?string, failed_parts: int}
     *         parse_error is the class of what was thrown (never its message,
     *         which may quote the mail), failed_parts the attachments skipped.
     */
    public function parseRawMessage(string $raw): array
    {
        $result = [
            'subject' => null,
            'from' => null,
            'to' => null,
            'message_id' => null,
            'body_text' => null,
            'body_html' => null,
            'attachments' => [],
            'parse_error' => null,
            'failed_parts' => 0,
        ];

        if (!class_exists('ZBateson\\MailMimeParser\\MailMimeParser')) {
            $result['parse_error'] = 'library not installed';
            return $result;
        }

        try {
            $parser = new \ZBateson\MailMimeParser\MailMimeParser();
            if ($this->debug) {
                if (function_exists('logMessage')) {
                    logMessage('DEBUG', 'MailParser: using ZBateson MailMimeParser');
                } else {
                    error_log('[DEBUG] MailParser: using ZBateson MailMimeParser');
                }
            }

            $message = $parser->parse($raw, false);

            // Extract subject
            if (method_exists($message, 'getHeaderValue')) {
                $result['subject'] = $message->getHeaderValue('subject');
            } elseif (method_exists($message, 'getHeader')) {
                $header = $message->getHeader('subject');
                $result['subject'] = $header !== null ? (string)$header : null;
            }

            // The Message-ID header, exactly as it arrived. Normalizing it — one
            // pair of angle brackets, whitespace, the length and charset limits —
            // is the storage service's decision, not the parser's (#229).
            if (method_exists($message, 'getHeaderValue')) {
                $messageId = $message->getHeaderValue('message-id');
                $result['message_id'] = $messageId !== null ? (string)$messageId : null;
            }

            // Extract from-address as a bare email (e.g. "user@example.com"),
            // the format the rest of the app expects.
            if (method_exists($message, 'getHeader')) {
                $fromHeader = $message->getHeader('from');
                if ($fromHeader !== null && method_exists($fromHeader, 'getEmail')) {
                    $result['from'] = $fromHeader->getEmail();
                } elseif ($fromHeader !== null) {
                    $result['from'] = (string)$fromHeader;
                }
            }
            if ($result['from'] === null && method_exists($message, 'getHeaderValue')) {
                $result['from'] = $message->getHeaderValue('from');
            }

            // Collect attachments
            $parts = [];
            if (method_exists($message, 'getAllAttachmentParts')) {
                $parts = $message->getAllAttachmentParts();
            } elseif (method_exists($message, 'getAttachmentParts')) {
                $parts = $message->getAttachmentParts();
            } elseif (method_exists($message, 'getAllParts')) {
                $parts = $message->getAllParts();
            }

            if (is_iterable($parts)) {
                foreach ($parts as $part) {
                    // One broken attachment must not cost the rest of the message.
                    try {
                        if (!is_object($part)) {
                            continue;
                        }

                        $contentId = null;
                        if (method_exists($part, 'getContentId')) {
                            $cid = $part->getContentId();
                            if ($cid !== null) {
                                $contentId = trim((string)$cid, "<> \t\n\r");
                            }
                        }

                        $ctype = $this->extractMimeType($part);

                        $filename = $this->extractFilename($part);
                        if ($filename === null) {
                            $normalizedType = strtolower((string)$ctype);
                            if ($contentId !== null && str_starts_with($normalizedType, 'image/')) {
                                // Inline image referenced by cid: with no filename — name it after its type
                                // so the attachment survives and the HTML body can resolve the reference.
                                $filename = 'inline-image' . $this->inlineImageExtension($normalizedType);
                            } else {
                                continue;
                            }
                        }

                        $data = $this->extractContent($part);
                        if ($data === null) {
                            continue;
                        }

                        $result['attachments'][] = [
                            'filename' => $filename,
                            'data' => $data,
                            'mime_type' => $ctype,
                            'content_id' => $contentId,
                        ];
                    } catch (\Throwable $_) {
                        $result['failed_parts']++;
                    }
                }
            }

            // Extract plain/text and html bodies
            if (method_exists($message, 'getTextContent')) {
                try {
                    $result['body_text'] = $message->getTextContent();
                } catch (\Throwable $e) {
                    $result['parse_error'] = get_class($e);
                }
            }
            if (method_exists($message, 'getHtmlContent')) {
                try {
                    $result['body_html'] = $message->getHtmlContent();
                } catch (\Throwable $e) {
                    $result['parse_error'] = get_class($e);
                }
            }
        } catch (\Throwable $e) {
            $result['parse_error'] = get_class($e);
        }

        return $result;
    }

    /**
     * Whether the MIME library can be used at all: null, or why not. It runs the
     * library on a small known-good message, so a half-installed vendor/ is told
     * apart from one message the library cannot handle.
     */
    public static function libraryError(): ?string
    {
        try {
            if (!class_exists('ZBateson\\MailMimeParser\\MailMimeParser')) {
                return 'library not installed';
            }
            $probe = (new self())->parseRawMessage(implode("\r\n", [
                'From: Probe <probe@example.com>',
                'Subject: =?UTF-8?Q?Probe_=C3=A5?=',
                'MIME-Version: 1.0',
                'Content-Type: multipart/mixed; boundary="b"',
                '',
                '--b',
                'Content-Type: text/plain; charset=iso-8859-1',
                'Content-Transfer-Encoding: quoted-printable',
                '',
                'probe =E5',
                '--b',
                'Content-Type: text/html; charset=utf-8',
                '',
                '<p>probe</p>',
                '--b',
                'Content-Type: application/octet-stream',
                'Content-Disposition: attachment; filename="probe.bin"',
                'Content-Transfer-Encoding: base64',
                '',
                'cHJvYmU=',
                '--b--',
                '',
            ]));
        } catch (\Throwable $e) {
            return get_class($e);
        }

        return $probe['parse_error'] ?? ($probe['failed_parts'] > 0 ? 'attachment decoding failed' : null);
    }

    /** Largest recovered body, in bytes: fits a MySQL TEXT column. */
    private const RECOVERED_BODY_BYTES = 60000;

    /**
     * What can be read from a raw message without the library: the top header
     * block (unfolded, RFC 2047 decoded) and the body as it arrived, as plain
     * text only. Everything returned is valid UTF-8.
     *
     * @return array{from: ?string, subject: ?string, message_id: ?string, body_text: ?string}
     */
    public static function recoverWithoutLibrary(string $raw): array
    {
        $split = preg_split('/\r?\n\r?\n/', $raw, 2);
        // Without a blank line there is no telling headers from body: keep it all.
        $body = $split[1] ?? $raw;
        $headers = (string) preg_replace('/\r?\n[ \t]+/', ' ', substr($split[0], 0, 65536));

        $header = static function (string $name) use ($headers): ?string {
            return preg_match('/^' . $name . ':[ \t]*([^\r\n]*)/mi', $headers, $m) === 1 ? trim($m[1]) : null;
        };

        $from = $header('From');
        if ($from !== null) {
            if (preg_match_all('/<([^<>\s]+@[^<>\s]+)>/', $from, $m) > 0) {
                $from = end($m[1]);
            } else {
                $from = preg_match('/[^\s<>(),;:"]+@[^\s<>(),;:"]+/', $from, $m) === 1 ? $m[0] : null;
            }
            $from = $from !== null ? substr(self::toUtf8($from), 0, 254) : null;
        }

        $subject = $header('Subject');
        if ($subject !== null) {
            $subject = self::toUtf8($subject);
            $decoded = function_exists('iconv_mime_decode')
                ? @iconv_mime_decode($subject, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8')
                : false;
            $subject = self::toUtf8($decoded !== false ? $decoded : $subject);
            $subject = mb_substr((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $subject), 0, 255, 'UTF-8');
        }

        $messageId = $header('Message-ID');

        $cut = substr($body, 0, self::RECOVERED_BODY_BYTES);
        if (strlen($body) > self::RECOVERED_BODY_BYTES) {
            // Do not leave half a UTF-8 character at the cut.
            $cut = (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', $cut);
        }
        $cut = mb_strcut(str_replace("\0", '', self::toUtf8($cut)), 0, self::RECOVERED_BODY_BYTES, 'UTF-8');

        return [
            'from' => $from,
            'subject' => $subject,
            'message_id' => $messageId !== null ? self::toUtf8($messageId) : null,
            'body_text' => $cut !== '' ? $cut : null,
        ];
    }

    /** Valid UTF-8 as it is; anything else is read as Windows-1252. */
    private static function toUtf8(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }

    private function extractFilename(object $part): ?string
    {
        if (method_exists($part, 'getFilename')) {
            $fn = $part->getFilename();
            return $fn !== null ? (string)$fn : null;
        }
        if (method_exists($part, 'getFileName')) {
            $fn = $part->getFileName();
            return $fn !== null ? (string)$fn : null;
        }
        return null;
    }

    private function extractContent(object $part): ?string
    {
        // An attachment must keep the bytes the sender attached. getContent()
        // charset-converts a text/* part to UTF-8, so a latin-1 .txt/.csv/.ics
        // would be saved re-encoded; getBinaryContentStream() only undoes the
        // transfer encoding (base64/quoted-printable) and leaves the charset
        // alone, which is what a file on disk has to hold (#212).
        if (method_exists($part, 'getBinaryContentStream')) {
            $stream = $part->getBinaryContentStream();
            if ($stream !== null) {
                return $stream->getContents();
            }
        }
        if (method_exists($part, 'getContent')) {
            $data = $part->getContent();
            return is_string($data) ? $data : null;
        }
        if (method_exists($part, 'getDecodedContent')) {
            $data = $part->getDecodedContent();
            return is_string($data) ? $data : null;
        }
        if (method_exists($part, 'getStream')) {
            $s = $part->getStream();
            if (is_resource($s)) {
                return stream_get_contents($s) ?: null;
            }
            if (is_object($s) && method_exists($s, 'getContents')) {
                return $s->getContents();
            }
        }
        return null;
    }

    private function inlineImageExtension(string $mimeType): string
    {
        return match (strtolower($mimeType)) {
            'image/png' => '.png',
            'image/jpeg' => '.jpg',
            'image/gif' => '.gif',
            'image/webp' => '.webp',
            default => '.bin',
        };
    }

    private function extractMimeType(object $part): ?string
    {
        if (method_exists($part, 'getContentType')) {
            return $part->getContentType();
        }
        if (method_exists($part, 'getMimeType')) {
            return $part->getMimeType();
        }
        return null;
    }
}
