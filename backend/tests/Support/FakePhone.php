<?php

namespace Tests\Support;

use CBOR\ByteStringObject;
use CBOR\MapObject;
use CBOR\NegativeIntegerObject;
use CBOR\TextStringObject;
use CBOR\UnsignedIntegerObject;
use OpenSSLAsymmetricKey;
use ParagonIE\ConstantTime\Base64UrlSafe;

/** A phone that keeps one passkey: answers the server's options the way a browser would. */
final class FakePhone
{
    private readonly OpenSSLAsymmetricKey $key;

    private readonly string $credentialId;

    private string $userHandle = '';

    public function __construct(private readonly string $origin = 'http://localhost:8000', private readonly string $domain = 'localhost')
    {
        $this->key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $this->credentialId = random_bytes(16);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function save(array $options, bool $verified = true): array
    {
        $this->userHandle = Base64UrlSafe::decodeNoPadding($options['user']['id']);
        $point = openssl_pkey_get_details($this->key)['ec'];
        $publicKey = MapObject::create()
            ->add(UnsignedIntegerObject::create(1), UnsignedIntegerObject::create(2))
            ->add(UnsignedIntegerObject::create(3), NegativeIntegerObject::create(-7))
            ->add(NegativeIntegerObject::create(-1), UnsignedIntegerObject::create(1))
            ->add(NegativeIntegerObject::create(-2), ByteStringObject::create(str_pad($point['x'], 32, "\0", STR_PAD_LEFT)))
            ->add(NegativeIntegerObject::create(-3), ByteStringObject::create(str_pad($point['y'], 32, "\0", STR_PAD_LEFT)));
        // Attested data, backed up, and (unless the phone saved it by itself) Face ID checked.
        $data = $this->authenticatorData($verified ? 0x5D : 0x58)
            .str_repeat("\0", 16).pack('n', strlen($this->credentialId)).$this->credentialId.$publicKey;
        $attestation = MapObject::create()
            ->add(TextStringObject::create('fmt'), TextStringObject::create('none'))
            ->add(TextStringObject::create('attStmt'), MapObject::create())
            ->add(TextStringObject::create('authData'), ByteStringObject::create($data));

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($this->clientData('webauthn.create', $options['challenge'])),
            'attestationObject' => Base64UrlSafe::encodeUnpadded((string) $attestation),
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function signIn(array $options, bool $verified = true): array
    {
        $data = $this->authenticatorData($verified ? 0x1D : 0x19);
        $client = $this->clientData('webauthn.get', $options['challenge']);
        openssl_sign($data.hash('sha256', $client, true), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $this->credential([
            'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
            'authenticatorData' => Base64UrlSafe::encodeUnpadded($data),
            'signature' => Base64UrlSafe::encodeUnpadded($signature),
            'userHandle' => Base64UrlSafe::encodeUnpadded($this->userHandle),
        ]);
    }

    private function authenticatorData(int $flags): string
    {
        return hash('sha256', $this->domain, true).chr($flags).pack('N', 0);
    }

    private function clientData(string $type, string $challenge): string
    {
        return json_encode(['type' => $type, 'challenge' => $challenge, 'origin' => $this->origin, 'crossOrigin' => false], JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param  array<string, string>  $response
     * @return array<string, mixed>
     */
    private function credential(array $response): array
    {
        $id = Base64UrlSafe::encodeUnpadded($this->credentialId);

        return ['id' => $id, 'rawId' => $id, 'type' => 'public-key', 'response' => $response, 'clientExtensionResults' => []];
    }
}
