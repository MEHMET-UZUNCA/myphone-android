<?php
/*
 * MyPhone - people & pictures from Microsoft Entra ID (cloud Active Directory, Microsoft 365), used by photos.php
 *
 * Only reads, with an application allowed to do so (User.Read.All), and only connects from the PBX to Microsoft.
 * Settings are in /etc/asterisk/myphone-cloud.ini, see README-TR.md
 */

final class MyPhoneCloud
{
    private const TRIES = 3;
    private const LONGEST_WAIT = 60;

    private string $graph;
    private string $token;
    private \CurlHandle $curl;

    public function __construct(private array $settings)
    {
        foreach (['tenant_id', 'client_id', 'client_secret'] as $key) {
            if (empty($settings[$key])) {
                throw new Exception("$key is missing");
            }
        }
        $this->graph = rtrim($settings['graph_server'] ?? 'https://graph.microsoft.com', '/') . '/v1.0/';
        $this->curl = curl_init();
        $login = rtrim($settings['login_server'] ?? 'https://login.microsoftonline.com', '/');
        [$status, $body] = $this->request($login . '/' . rawurlencode($settings['tenant_id']) . '/oauth2/v2.0/token', [], http_build_query([
            'grant_type' => 'client_credentials',
            'client_id' => $settings['client_id'],
            'client_secret' => $settings['client_secret'],
            'scope' => 'https://graph.microsoft.com/.default',
        ]));
        $answer = json_decode($body, true);
        if ($status !== 200 || empty($answer['access_token'])) {
            // First line only: it tells what is wrong, e.g. "AADSTS7000222: The provided client secret keys are expired"
            throw new Exception("login: HTTP $status " . strtok((string)($answer['error_description'] ?? ''), "\r\n"));
        }
        $this->token = $answer['access_token'];
    }

    /**
     * People having one of these extensions, by extension. When several do, an enabled account wins.
     * @param string[] $extensions
     */
    public function people(array $extensions): array
    {
        $field = $this->settings['extension_field'] ?? 'businessPhones';
        $attributes = str_starts_with($field, 'extensionAttribute') ? 'onPremisesExtensionAttributes' : $field;
        $url = $this->graph . 'users?$top=999&$select=id,displayName,mail,jobTitle,companyName,department,mobilePhone,accountEnabled,' . rawurlencode($attributes);
        $known = array_fill_keys($extensions, true);
        $people = [];
        while ($url !== null) {
            [$status, $body] = $this->request($url, ["Authorization: Bearer $this->token"]);
            $answer = json_decode($body, true);
            if ($status !== 200 || !isset($answer['value'])) {
                throw new Exception("users: HTTP $status " . ($answer['error']['message'] ?? ''));
            }
            foreach ($answer['value'] as $user) {
                $numbers = $attributes === $field ? (array)($user[$field] ?? []) : [$user[$attributes][$field] ?? ''];
                $number = self::extension($numbers, $known);
                $enabled = ($user['accountEnabled'] ?? true) !== false;
                if ($number === null || (isset($people[$number]) && (!$enabled || $people[$number]['enabled']))) {
                    continue;
                }
                $people[$number] = [
                    'id' => (string)$user['id'],
                    'enabled' => $enabled,
                    'name' => trim((string)($user['displayName'] ?? '')),
                    'company' => trim((string)($user['companyName'] ?? '')),
                    'department' => trim((string)($user['department'] ?? '')),
                    'title' => trim((string)($user['jobTitle'] ?? '')),
                    'email' => trim((string)($user['mail'] ?? '')),
                    'mobile' => trim((string)($user['mobilePhone'] ?? '')),
                ];
            }
            $url = $answer['@odata.nextLink'] ?? null;
            if ($url !== null && !str_starts_with($url, $this->graph)) {
                throw new Exception('users: unexpected next page'); // Token must only be sent to Microsoft
            }
        }
        return $people;
    }

    /** Null when that person doesn't have a picture. */
    public function picture(string $id): ?string
    {
        [$status, $body] = $this->request($this->graph . 'users/' . rawurlencode($id) . '/photo/$value', ["Authorization: Bearer $this->token"]);
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw new Exception("picture: HTTP $status");
        }
        return $body;
    }

    /** "301", "Dahili 301" or "+90 392 000 00 00 x301", if there is such an extension on the PBX. */
    public static function extension(array $numbers, array $known): ?string
    {
        foreach ($numbers as $number) {
            $number = trim((string)$number);
            if (preg_match('/^[0-9]{1,20}\z/', $number) && isset($known[$number])) {
                return $number;
            }
            if (preg_match('/(?:x|ext\.?|dahili|dah\.?|#)\s*:?\s*([0-9]{1,20})\z/iu', $number, $match) && isset($known[$match[1]])) {
                return $match[1];
            }
        }
        return null;
    }

    private function request(string $url, array $headers, ?string $post = null): array
    {
        for ($try = 1; ; $try++) {
            $wait = 2 * $try;
            curl_reset($this->curl);
            curl_setopt_array($this->curl, [
                CURLOPT_URL => $url,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HEADERFUNCTION => function ($curl, string $header) use (&$wait): int {
                    if (preg_match('/^retry-after:\s*([0-9]+)/i', $header, $match)) {
                        $wait = (int)$match[1];
                    }
                    return strlen($header);
                },
            ]);
            if ($post !== null) {
                curl_setopt($this->curl, CURLOPT_POSTFIELDS, $post);
            }
            $body = curl_exec($this->curl);
            $status = curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE);
            $temporary = $body === false || $status === 429 || $status >= 500;
            if (!$temporary || $try >= self::TRIES || $wait > self::LONGEST_WAIT) {
                if ($body === false) {
                    throw new Exception('connection: ' . curl_error($this->curl));
                }
                return [$status, $body];
            }
            sleep($wait);
        }
    }
}
