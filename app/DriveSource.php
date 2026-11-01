<?php
declare(strict_types=1);
namespace Talos;
interface SourceDriveClient
{
    public function files(string $folder): array;
    public function metadata(string $file): array;
    public function download(
        string $file,
        string $destination,
        int $limit,
    ): void;
}
function driveFolderId(string $value): string
{
    if (preg_match('/^[a-zA-Z0-9_-]{10,150}$/D', $value)) {
        return $value;
    }
    $p = parse_url($value);
    if (
        ($p["scheme"] ?? "") !== "https" ||
        ($p["host"] ?? "") !== "drive.google.com" ||
        !preg_match(
            '#^/drive/(?:u/[0-9]+/)?folders/([a-zA-Z0-9_-]{10,150})/?$#D',
            $p["path"] ?? "",
            $m,
        )
    ) {
        throw new \DomainException(
            "Χρειάζεται σύνδεσμος φακέλου Google Drive, όχι μεμονωμένου αρχείου.",
        );
    }
    return $m[1];
}
function validateServiceAccount(string $raw): array
{
    if (strlen($raw) > 65536) {
        throw new \DomainException("Υπερβολικό αρχείο διαπιστευτηρίων.");
    }
    try {
        $v = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    } catch (\Throwable) {
        throw new \DomainException("Μη έγκυρο JSON λογαριασμού υπηρεσίας.");
    }
    if (
        ($v["type"] ?? "") !== "service_account" ||
        !filter_var($v["client_email"] ?? "", FILTER_VALIDATE_EMAIL) ||
        !str_ends_with($v["client_email"], ".iam.gserviceaccount.com")
    ) {
        throw new \DomainException(
            "Χρειάζεται JSON Service Account της Google.",
        );
    }
    $key = openssl_pkey_get_private($v["private_key"] ?? "");
    $details = $key ? openssl_pkey_get_details($key) : false;
    if (
        !$details ||
        $details["type"] !== OPENSSL_KEYTYPE_RSA ||
        $details["bits"] < 2048
    ) {
        throw new \DomainException("Μη έγκυρο ιδιωτικό κλειδί Google.");
    }
    return [
        "type" => "service_account",
        "client_email" => $v["client_email"],
        "private_key" => $v["private_key"],
    ];
}
function driveAssertion(array $sa): string
{
    $b64 = fn($s) => rtrim(strtr(base64_encode($s), "+/", "-_"), "=");
    $now = time();
    $body =
        $b64(
            json_encode(
                ["alg" => "RS256", "typ" => "JWT"],
                JSON_THROW_ON_ERROR,
            ),
        ) .
        "." .
        $b64(
            json_encode(
                [
                    "iss" => $sa["client_email"],
                    "scope" => "https://www.googleapis.com/auth/drive.readonly",
                    "aud" => "https://oauth2.googleapis.com/token",
                    "iat" => $now,
                    "exp" => $now + 3600,
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    if (
        !openssl_sign(
            $body,
            $signature,
            $sa["private_key"],
            OPENSSL_ALGO_SHA256,
        )
    ) {
        throw new \RuntimeException("Αποτυχία υπογραφής σύνδεσης Google.");
    }
    return $body . "." . $b64($signature);
}
class GoogleSourceClient implements SourceDriveClient
{
    private string $token;
    private mixed $downloadProgress = null;
    private float $lastProgress = 0;
    public function onDownloadProgress(?callable $callback): void
    {
        $this->downloadProgress = $callback;
        $this->lastProgress = 0;
    }
    public function __construct(array $sa)
    {
        if (!function_exists("curl_init")) {
            throw new \DomainException(
                "Για το Google Drive χρειάζεται η επέκταση PHP cURL.",
            );
        }
        $response = $this->request(
            "https://oauth2.googleapis.com/token",
            http_build_query([
                "grant_type" => "urn:ietf:params:oauth:grant-type:jwt-bearer",
                "assertion" => driveAssertion($sa),
            ]),
            false,
        );
        $v = json_decode($response, true);
        if (empty($v["access_token"]) || !is_string($v["access_token"])) {
            throw new \DomainException(
                "Η Google δεν επέστρεψε διαπιστευτήριο πρόσβασης.",
            );
        }
        $this->token = $v["access_token"];
    }
    private function request(
        string $url,
        ?string $post = null,
        bool $auth = true,
        ?string $destination = null,
        int $limit = 2097152,
    ): string {
        $p = parse_url($url);
        if (
            ($p["scheme"] ?? "") !== "https" ||
            !in_array(
                $p["host"] ?? "",
                ["www.googleapis.com", "oauth2.googleapis.com"],
                true,
            )
        ) {
            throw new \LogicException("Μη επιτρεπόμενο Google endpoint.");
        }
        $ch = curl_init($url);
        $out = $destination ? fopen($destination, "wb") : null;
        $body = "";
        $bytes = 0;
        if ($destination && !$out) {
            throw new \RuntimeException(
                "Δεν δημιουργήθηκε ιδιωτικό αρχείο λήψης.",
            );
        }
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $destination ? 600 : 25,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => $auth
                ? ["Authorization: Bearer " . $this->token]
                : ["Content-Type: application/x-www-form-urlencoded"],
            CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (
                &$body,
                &$bytes,
                $out,
                $limit,
            ) {
                $bytes += strlen($chunk);
                if (
                    $out &&
                    $this->downloadProgress &&
                    microtime(true) - $this->lastProgress >= 0.5
                ) {
                    ($this->downloadProgress)($bytes);
                    $this->lastProgress = microtime(true);
                }
                if ($bytes > $limit) {
                    return 0;
                }
                if ($out) {
                    $written = fwrite($out, $chunk);
                    return $written === false ? 0 : $written;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($post !== null) {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $post,
            ]);
        }
        try {
            $ok = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if (!$ok || $code < 200 || $code >= 300) {
                $hint = match ($code) {
                    401
                        => "Αποτυχία εξουσιοδότησης Google. Ελέγξτε το κλειδί και την ώρα του server.",
                    403
                        => "Η Google αρνήθηκε την πρόσβαση. Ελέγξτε Drive API και κοινοποίηση φακέλου στον λογαριασμό υπηρεσίας.",
                    404
                        => "Δεν βρέθηκε ο φάκελος/αρχείο ή δεν υπάρχει πρόσβαση.",
                    429
                        => "Προσωρινό όριο Google API. Η εργασία μπορεί να επαναληφθεί αργότερα.",
                    default => "Αποτυχία σύνδεσης ή λήψης Google Drive.",
                };
                throw new \DomainException($hint . " HTTP " . $code . ".");
            }
            return $body;
        } finally {
            if ($out) {
                fclose($out);
            }
            curl_close($ch);
        }
    }
    private function json(string $path, array $query = []): array
    {
        $raw = $this->request(
            "https://www.googleapis.com/drive/v3/" .
                $path .
                "?" .
                http_build_query($query),
        );
        try {
            $v = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new \DomainException("Μη έγκυρη απάντηση Google Drive.");
        }
        if (!is_array($v)) {
            throw new \DomainException("Μη έγκυρα δεδομένα Google Drive.");
        }
        return $v;
    }
    public function files(string $folder): array
    {
        $all = [];
        $next = null;
        do {
            $q = [
                "q" =>
                    "'" .
                    driveFolderId($folder) .
                    "' in parents and trashed = false",
                "fields" =>
                    "nextPageToken,incompleteSearch,files(id,name,mimeType,size,modifiedTime,version,md5Checksum,parents,capabilities(canDownload))",
                "pageSize" => 100,
                "supportsAllDrives" => "true",
                "includeItemsFromAllDrives" => "true",
            ];
            if ($next) {
                $q["pageToken"] = $next;
            }
            $v = $this->json("files", $q);
            if (!empty($v["incompleteSearch"])) {
                throw new \DomainException(
                    "Η λίστα Google Drive είναι ελλιπής. Δεν επιλέχθηκε αρχείο.",
                );
            }
            $all = array_merge($all, $v["files"] ?? []);
            $next = $v["nextPageToken"] ?? null;
            if (count($all) > 5000) {
                throw new \DomainException(
                    "Ο φάκελος πηγής υπερβαίνει τα 5.000 αρχεία.",
                );
            }
        } while ($next);
        return $all;
    }
    public function metadata(string $file): array
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{10,150}$/D', $file)) {
            throw new \DomainException("Μη έγκυρο ID αρχείου Drive.");
        }
        return $this->json("files/" . rawurlencode($file), [
            "fields" =>
                "id,name,mimeType,size,modifiedTime,version,md5Checksum,parents,capabilities(canDownload)",
            "supportsAllDrives" => "true",
        ]);
    }
    public function download(
        string $file,
        string $destination,
        int $limit,
    ): void {
        if (!preg_match('/^[a-zA-Z0-9_-]{10,150}$/D', $file)) {
            throw new \DomainException("Μη έγκυρο ID αρχείου Drive.");
        }
        $this->request(
            "https://www.googleapis.com/drive/v3/files/" .
                rawurlencode($file) .
                "?alt=media&supportsAllDrives=true",
            null,
            true,
            $destination,
            $limit,
        );
    }
}
