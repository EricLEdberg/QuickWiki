<?php
/**
 * clsEncryption
 *
 * Small-payload symmetric encryption using authenticated AES-256-GCM.
 *
 * Configuration:
 *   KEY1: Base64-encoded secret containing at least 16 random bytes.
 *         Use 32 cryptographically random bytes for new deployments.
 *
 * Keep KEY1 stable across application instances and protect it outside the
 * web root and source control. The automatically generated fallback key is
 * ephemeral and is suitable only for development/testing.
 *
 * Ciphertext format:
 *   CE2. + Base64(nonce || authentication tag || ciphertext)
 *
 * This version intentionally supports only the authenticated CE2 format.
 * Older AES-256-CBC ciphertext is not decrypted by this class.
 * 
 * This class was updated around 12/26 using ChatCPT to provide a more secure AES-256-GCM implementation.
 * It is not compatible with the previous AES-256-CBC implementation.  
 * See:  phpEncryption_v1.php for a verion that is compatible with the previous AES-256-CBC and this newer implementation.
 * 
 * Eric L. Edberg 2026-12-17
 * 
 */

namespace clsEncryption;

class clsEncryption
{
    public $config = [];
    public $Version = '2.0.0';
    public $error = null;

    private const GCM_PREFIX = 'CE2.';
    private const GCM_CIPHER = 'aes-256-gcm';
    private const GCM_NONCE_BYTES = 12;
    private const GCM_TAG_BYTES = 16;
    private const HKDF_INFO = 'clsEncryption AES-256-GCM key v2';

    public function __construct(array $aOptions = [])
    {
        if (!extension_loaded('openssl')) {
            throw new \RuntimeException('clsEncryption requires the PHP OpenSSL extension.');
        }
        if (!in_array(self::GCM_CIPHER, openssl_get_cipher_methods(), true)) {
            throw new \RuntimeException('This OpenSSL installation does not support AES-256-GCM.');
        }
        if (!function_exists('hash_hkdf')) {
            throw new \RuntimeException('clsEncryption requires hash_hkdf().');
        }

        $this->config = $aOptions;

        if (!$this->readINI()) {
            throw new \RuntimeException($this->config['error'] ?? 'Unable to load encryption key.');
        }

        // Convenient fallback for development only; it changes on each instance.
        if (!isset($this->config['KEY1'])) {
            $this->config['KEY1'] = base64_encode(random_bytes(32));
        }

        if (!$this->setKeys($this->config['KEY1'])) {
            throw new \InvalidArgumentException($this->config['error'] ?? 'Invalid encryption key.');
        }
    }

    /**
     * Load KEY1 from an INI-style key file.
     */
    private function readINI(): bool
    {
        if (empty($this->config['ENVKEYFILE'])) {
            return true;
        }

        $path = $this->config['ENVKEYFILE'];
        if (!is_string($path) || !is_file($path) || !is_readable($path)) {
            $this->config['error'] = 'ENVKEYFILE does not exist or is not readable.';
            return false;
        }

        $env = @parse_ini_file($path, false, INI_SCANNER_RAW);
        if (!is_array($env) || !isset($env['KEY1'])) {
            $this->config['error'] = 'ENVKEYFILE is invalid or does not contain KEY1.';
            return false;
        }

        $this->config['KEY1'] = $env['KEY1'];
        return true;
    }

    /**
     * Set the Base64-encoded master key.
     * At least 16 decoded bytes are required; 32 random bytes are recommended.
     */
    public function setKeys($xKey1): bool
    {
        if (!is_string($xKey1) || $xKey1 === '') {
            $this->config['error'] = 'KEY1 must be a non-empty Base64-encoded string.';
            return false;
        }

        $key = base64_decode($xKey1, true);
        if ($key === false || strlen($key) < 16) {
            $this->config['error'] = 'KEY1 must be valid Base64 and decode to at least 16 bytes.';
            return false;
        }

        $this->config['KEY1'] = $xKey1;
        unset($this->config['KEY2'], $this->config['error']);
        $this->error = null;
        return true;
    }

    /**
     * Derive a 256-bit AES key from KEY1 using HKDF-SHA256.
     * HKDF does not add entropy; KEY1 must itself be a strong random secret.
     */
    private function getGcmKey(): string
    {
        $masterKey = base64_decode($this->config['KEY1'], true);
        if ($masterKey === false || strlen($masterKey) < 16) {
            throw new \RuntimeException('AES-256-GCM requires KEY1 to contain at least 16 decoded bytes.');
        }

        return hash_hkdf('sha256', $masterKey, 32, self::HKDF_INFO);
    }

    /**
     * Encrypt a string using AES-256-GCM.
     *
     * @return string|false CE2-prefixed, Base64-encoded authenticated ciphertext.
     */
    public function encryptData($data)
    {
        if (!is_string($data)) {
            $this->error = 'Data to encrypt must be a string.';
            return false;
        }

        try {
            $nonce = random_bytes(self::GCM_NONCE_BYTES);
            $key = $this->getGcmKey();
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }

        $tag = '';
        $ciphertext = openssl_encrypt(
            $data,
            self::GCM_CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag,
            '',
            self::GCM_TAG_BYTES
        );

        if ($ciphertext === false || strlen($tag) !== self::GCM_TAG_BYTES) {
            $this->error = 'AES-GCM encryption failed.';
            return false;
        }

        $this->error = null;
        return self::GCM_PREFIX . base64_encode($nonce . $tag . $ciphertext);
    }

    /**
     * Decrypt only the authenticated CE2 AES-256-GCM format.
     *
     * @return string|false
     */
    public function decryptData($input)
    {
        if (!is_string($input) || strncmp($input, self::GCM_PREFIX, strlen(self::GCM_PREFIX)) !== 0) {
            $this->error = 'Unsupported encrypted data format.';
            return false;
        }

        $encoded = substr($input, strlen(self::GCM_PREFIX));
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < self::GCM_NONCE_BYTES + self::GCM_TAG_BYTES) {
            $this->error = 'Invalid AES-GCM message encoding or length.';
            return false;
        }

        $nonce = substr($raw, 0, self::GCM_NONCE_BYTES);
        $tag = substr($raw, self::GCM_NONCE_BYTES, self::GCM_TAG_BYTES);
        $ciphertext = substr($raw, self::GCM_NONCE_BYTES + self::GCM_TAG_BYTES);

        try {
            $key = $this->getGcmKey();
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            return false;
        }

        $plaintext = openssl_decrypt(
            $ciphertext,
            self::GCM_CIPHER,
            $key,
            OPENSSL_RAW_DATA,
            $nonce,
            $tag
        );

        if ($plaintext === false) {
            $this->error = 'AES-GCM authentication failed or decryption was unsuccessful.';
            return false;
        }

        $this->error = null;
        return $plaintext;
    }

    /**
     * URL-encode the encrypted representation for use in a URL or cookie value.
     */
    public function EncryptDataUrl($xString)
    {
        $encrypted = $this->encryptData($xString);
        return ($encrypted === false) ? false : rawurlencode($encrypted);
    }

    /**
     * Decode a URL-encoded encrypted value and decrypt it.
     */
    public function DecryptDataUrl($xString)
    {
        if (!is_string($xString) || $xString === '') {
            $this->error = 'URL encrypted input must be a non-empty string.';
            return false;
        }

        return $this->decryptData(rawurldecode($xString));
    }

    public function strToHex($string)
    {
        return is_string($string) ? strtoupper(bin2hex($string)) : false;
    }

    public function hexToStr($hex)
    {
        if (!is_string($hex) || (strlen($hex) % 2) !== 0 || !ctype_xdigit($hex)) {
            return false;
        }

        $result = hex2bin($hex);
        return ($result === false) ? false : $result;
    }

    /**
     * Parse delimited name/value pairs. Pairs without a separator are skipped.
     * For arbitrary or nested values, use JSON instead.
     */
    public function strToNameValueArray($inputString, $split1 = ',', $split2 = '=')
    {
        if (!is_string($inputString) || $inputString === '') {
            return [];
        }
        if (!is_string($split1) || $split1 === '') {
            $split1 = ',';
        }
        if (!is_string($split2) || $split2 === '') {
            $split2 = '=';
        }

        $result = [];
        foreach (explode($split1, $inputString) as $pair) {
            $parts = explode($split2, $pair, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $name = trim($parts[0]);
            $value = trim($parts[1]);

            if (array_key_exists($name, $result)) {
                if (!is_array($result[$name])) {
                    $result[$name] = [$result[$name]];
                }
                $result[$name][] = $value;
            } else {
                $result[$name] = $value;
            }
        }

        return $result;
    }

    /**
     * Self-tests for the current AES-256-GCM implementation only.
     * Returns results without printing output.
     */
    public function ExecuteTests(): array
    {
        $results = [];
        $sample = "Cookie test: spaces, punctuation !? and UTF-8: café";
        $binarySample = "\x00\x01binary\xffdata";

        $run = function (string $name, callable $test) use (&$results): void {
            try {
                $passed = (bool) $test();
                $results[$name] = [
                    'passed' => $passed,
                    'detail' => $passed ? 'PASS' : 'FAIL'
                ];
            } catch (\Throwable $e) {
                $results[$name] = [
                    'passed' => false,
                    'detail' => 'ERROR: ' . $e->getMessage()
                ];
            }
        };

        $run('AES-256-GCM string round trip', function () use ($sample) {
            $encrypted = $this->encryptData($sample);
            return is_string($encrypted)
                && strpos($encrypted, self::GCM_PREFIX) === 0
                && $this->decryptData($encrypted) === $sample;
        });

        $run('AES-256-GCM empty string', function () {
            $encrypted = $this->encryptData('');
            return is_string($encrypted) && $this->decryptData($encrypted) === '';
        });

        $run('AES-256-GCM binary data', function () use ($binarySample) {
            $encrypted = $this->encryptData($binarySample);
            return is_string($encrypted) && $this->decryptData($encrypted) === $binarySample;
        });

        $run('AES-256-GCM tamper detection', function () use ($sample) {
            $encrypted = $this->encryptData($sample);
            if (!is_string($encrypted)) {
                return false;
            }

            $payload = substr($encrypted, strlen(self::GCM_PREFIX));
            $raw = base64_decode($payload, true);
            if ($raw === false || $raw === '') {
                return false;
            }

            $last = strlen($raw) - 1;
            $raw[$last] = chr(ord($raw[$last]) ^ 1);
            $tampered = self::GCM_PREFIX . base64_encode($raw);
            return $this->decryptData($tampered) === false;
        });

        $run('AES-256-GCM wrong-key rejection', function () use ($sample) {
            $encrypted = $this->encryptData($sample);
            if (!is_string($encrypted)) {
                return false;
            }

            $other = new self(['KEY1' => base64_encode(random_bytes(32))]);
            return $other->decryptData($encrypted) === false;
        });

        $run('URL-encoded AES-GCM round trip', function () use ($sample) {
            $encrypted = $this->EncryptDataUrl($sample);
            return is_string($encrypted) && $this->DecryptDataUrl($encrypted) === $sample;
        });

        return $results;
    }
}
?>
