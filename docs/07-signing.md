# Signing

Manual 11 requires every DFE and every event to carry an XMLDSig signature with
the XAdES-BES properties (SIGN-R, p.40; §7.20, p.57). This page covers the
signing credentials, the checks made on them, and the exact shape of the
signature the package writes. The signer runs on ext-openssl and DOM only; no
XMLDSig library is loaded at runtime.

## Credentials

`Contracts\CertificateLoader::load(CertificateConfig $config): SigningCredentials`
reads the credentials from the disk `efatura.certificates.disk`. The container
binds it to `Signing\OpenSslCertificateLoader`. Two formats are accepted, told
apart by content:

- PEM: `certificate_path` holds the certificate (`-----BEGIN CERTIFICATE-----`)
  and `private_key_path` the private key. An encrypted key is opened with
  `passphrase`.
- PKCS#12: `certificate_path` holds the `.p12`/`.pfx` file with the certificate
  and the key, opened with `passphrase`, and `private_key_path` stays null.

```dotenv
EFATURA_CERTIFICATES_DISK=local
EFATURA_CERTIFICATE_PATH=efatura/certificate.p12
EFATURA_PRIVATE_KEY_PASSPHRASE=...
```

Paths are relative to the disk, without traversal. Keep the files on a private
disk. The files hold the credentials themselves: a file whose content is a
`file://` reference to another location fails with `certificate.invalid`, so
OpenSSL never reads outside the disk.

The loader then checks that:

- the key belongs to the certificate (`certificate.key_mismatch`);
- the key is RSA of at least 2048 bits (`certificate.key_unsupported`);
- the certificate is valid at the package clock: not before its start
  (`certificate.not_yet_valid`) and not at or after its end
  (`certificate.expired`);
- when the certificate has a `keyUsage` extension, it allows
  `digitalSignature` or `nonRepudiation` (`certificate.usage_invalid`).

A missing path fails with `certificate.missing`, an unreadable file or disk with
`certificate.unreadable`, a file that is not a certificate, a key or a PKCS#12
with `certificate.invalid`, a wrong passphrase with
`certificate.passphrase_invalid`, and a PKCS#12 encrypted with an algorithm the
installed OpenSSL no longer loads (such as RC2 under OpenSSL 3 without the
legacy provider) with `certificate.pkcs12_unsupported`; re-export that file with
AES. Every failure is a `CertificateException`
whose `field` and message name only the configuration key
(`efatura.certificates.certificate_path`), never the path, the passphrase or an
OpenSSL message. The OpenSSL error queue is emptied before and after each
operation.

### Credentials held in memory

An application that keeps the credentials encrypted elsewhere (one company per
row, in a database or an object store) decrypts them in memory and passes the
bytes, so nothing is written to a disk:

```php
use Akira\Efatura\Configuration\CertificateConfig;

$certificates = CertificateConfig::fromContents(
    certificate: $certificatePem,  // PEM certificate, or the PKCS#12 bundle
    privateKey: $privateKeyPem,    // PEM key; null with a PKCS#12 bundle
    passphrase: $passphrase,       // null when the key is not encrypted
    caBundlePath: null,            // optional bundle on $disk
    disk: 'local',                 // read only for the CA bundle
);
```

The constructor takes the same two values as its last arguments,
`certificate` and `privateKey`. The bytes follow the rules of the files: the
format is told apart by content, a `file://` reference fails with
`certificate.invalid`, an empty value with `certificate.unreadable`, a PEM
certificate without a key with `certificate.missing` and a PKCS#12 bundle with
a key with `certificate.invalid`. Giving a certificate or a key both as bytes
and as a path fails with `ConfigurationException`
(`configuration.ambiguous_source`). The bytes are kept like the passphrase:
`certificate()` and `privateKey()` return them, `var_dump()` and
`json_encode()` show `[redacted]`, and `serialize()` throws. The CA bundle is
still read from the disk when `caBundlePath` is set.

### ICP-CV and the CA bundle

In repository 1 (production) the authority only accepts certificates issued
under the Cabo Verde public key infrastructure, ICP-CV (REPO-LV, p.40). The
Manual says nothing about repositories 2 and 3, and the package does not ship
the ICP-CV certificate authorities. To verify the chain locally, put the CA
certificates in one PEM file on the same disk and set
`efatura.certificates.ca_bundle_path` (`EFATURA_CA_BUNDLE_PATH`); a certificate
the bundle does not trust fails with `certificate.untrusted`. Without a bundle
no chain is checked, and a production certificate outside ICP-CV is only
refused by the authority.

The bundle is the only trust anchor. The system certificate locations
(`/etc/ssl/certs`, `SSL_CERT_DIR`, `SSL_CERT_FILE`) are never consulted, so a
certificate from a public CA is not trusted because the host trusts it. The
bundle may hold several certificates and text between them, but every PEM block
in it must be a certificate that OpenSSL reads; a bundle with no certificate, a
damaged certificate or another kind of block (a private key, for instance) fails
closed with `certificate.untrusted`. The loader copies the bundle into a private
directory under the system temporary directory for OpenSSL and removes it
before it returns.

### Handling the credentials

`Signing\SigningCredentials` holds the OpenSSL certificate and key handles, the
DER certificate, the RFC 4514 issuer name, the decimal serial number and the
validity window. Its `var_dump()`, `print_r()` and `json_encode()` output shows
only the issuer, the serial and the dates, and `serialize()` throws
`DefinitionException` (`definition.credentials_serialization`), so the key never
reaches a queue payload, a cache or a log. Load the credentials where they are
used instead of passing them to a job.

## Signing

`Contracts\XmlSigner::sign(string $xml, SigningCredentials $credentials, SignatureProfile $profile = SignatureProfile::Enveloped): SignedXml`
signs an unsigned `Dfe` or `Event` written by the [XML actions](05-xml.md). The
container binds it to `Signing\XadesBesXmlSigner`. It parses the XML with the
same hardened parser as the schema validator (no network, no DTD) and refuses:

- a root other than `Dfe` or `Event` in the e-Fatura namespace
  (`signature.unsupported_root`);
- a root whose `Id` is not an IUD with a valid check digit (for `Dfe`) or an
  event ID (for `Event`) (`signature.missing_id`);
- a document that already contains a `ds:Signature`
  (`signature.already_signed`).

After signing, the signer verifies the `SignatureValue` against the certificate
and fails with `signature.failed` when it does not verify. These are
`SignatureException`s. XML the parser refuses fails before any of these checks
with the parser's `SchemaValidationException`: `xml.doctype_forbidden` for a
document type declaration and `xml.malformed` for XML that is not well formed.

`SignedXml` carries the signed XML, the signed `Id`, the profile, the signing
time and the certificate digest, issuer and serial written in the signature.

### Profiles

- `Enveloped` (the default in every action): `ds:Signature` is appended as the
  last child of `Dfe` or `Event`, as `EnvelopedSignature.xsd` allows.
- `InternallyDetached`: the output root is `internally-detached`, without a
  namespace, holding `ds:Signature` followed by the `Dfe` or `Event`, as
  `InternallyDetachedSignature.xsd` defines.

### Structure

The signature follows the official examples of 2024-05-27:

| Element | Value |
| --- | --- |
| Prefixes | `ds:` for `http://www.w3.org/2000/09/xmldsig#`, `xades:` for `http://uri.etsi.org/01903/v1.3.2#` |
| `ds:Signature@Id` | `EmitterPartySignatureId` |
| `CanonicalizationMethod` | `http://www.w3.org/TR/2001/REC-xml-c14n-20010315` (inclusive C14N 1.0) |
| `SignatureMethod` | `http://www.w3.org/2001/04/xmldsig-more#rsa-sha256` |
| First `Reference` | `Id="DataReferenceId"`, `URI="#<Id of the root>"`; transform `enveloped-signature` in the enveloped profile, none in the detached one |
| Second `Reference` | `URI="#SignedPropertiesId"`, `Type="http://uri.etsi.org/01903#SignedProperties"`, transform inclusive C14N |
| `DigestMethod` | `http://www.w3.org/2001/04/xmlenc#sha256` |
| `KeyInfo` | `X509Data/X509Certificate` with the signing certificate only |
| `xades:QualifyingProperties` | `Target="#EmitterPartySignatureId"` inside `ds:Object` |
| `xades:SignedProperties@Id` | `SignedPropertiesId` |
| `SigningTime` | Cabo Verde time as `Y-m-d\TH:i:s`, without an offset |
| `SigningCertificate/Cert` | `CertDigest` (SHA-256 of the DER certificate) and `IssuerSerial` |
| `X509IssuerName` | RFC 4514 (most specific RDN first, comma separated) |
| `X509SerialNumber` | decimal, of any length |
| `DataObjectFormat` | `ObjectReference="#DataReferenceId"`, `MimeType` `text/xml` |

Digests are computed on the nodes of the final document, so the canonical form
of the enveloped root includes the namespace it inherits. The test suite checks
every signature with `robrichards/xmlseclibs`, an implementation independent of
the signer, and checks that changing a signed value breaks it.

The signing time is the package clock in Cabo Verde time, like every other
date-time the package writes: the Manual sets no offset for date-times (§7.21,
p.57) and the examples have none.

### Where the examples disagree

- The enveloped example has only `enveloped-signature` on the data reference
  and gives `SignedProperties` the exclusive C14N URI without its `#`, which is
  not a valid algorithm URI. The other examples use inclusive C14N on
  `SignedProperties`; the package does the same, and keeps
  `enveloped-signature` alone on the data reference in the enveloped profile.
- `99 Event.xml` points its data reference at an IUD instead of the event `Id`;
  the package always references the `Id` of the signed root.
- §9.2 (p.63-64) asks for the xmldsig namespace without prefixes, while figure
  14 (p.71) and every example use `ds:` and `xades:`. The package follows the
  examples.
- Only one example has `SignatureProductionPlace`; the package omits it.

### Signature values the package fixes

- `X509IssuerName` is written in RFC 4514 order, comma separated.
- `SigningTime` is Cabo Verde time without an offset and without fractional
  seconds, as in the examples.
- The data reference carries `enveloped-signature` alone in the enveloped
  profile; a verifier that also applies inclusive C14N there obtains the same
  digest.
- Both the enveloped and the detached profile are signed, from a PEM pair or a
  PKCS#12 bundle with an optional passphrase, and the certificate is checked
  before signing.

### Schema validation of signed XML

Preparation validates the unsigned XML against the XSD (§9.4, p.64) and then
signs it; it does not validate the signed XML again. `ds:X509SerialNumber` is an
`xs:integer`, and libxml before 2.11 refuses values above 64 bits, while ICP-CV
serial numbers can have up to 20 bytes. `LibxmlSchemaValidator` therefore drops
the one violation libxml reports as "`'<digits>' is not a valid value of the
atomic type 'xs:integer'`" on `ds:X509SerialNumber` when the value is a decimal
integer (`Xml\SerialNumberTolerance`). The rule does not depend on the libxml
version: a newer libxml never reports it, and any other violation, on that
element or elsewhere, still fails the validation.

## Verifying a signature

`Actions\VerifyXmlSignatureAction::handle(DOMDocument|string $xml): SignatureVerification`
checks a signed `Dfe` or `Event` the way this package writes it. It reads a
`DOMDocument` as given and parses a string with the hardened parser, so XML that
is not well formed fails with `xml.malformed` and a document type declaration
(the vector of an XXE attempt) with `xml.doctype_forbidden`, both as
`SchemaValidationException`. It never signs, stores or sends anything. A
`DOMDocument` built in memory may hold what no serialization can reproduce, such
as a comment containing `--`; when an element the check canonicalizes cannot be
read back, `handle()` throws a `SignatureException` with
`signature.canonicalization_failed`.

It accepts exactly what the signer emits and nothing else:

- one `ds:Signature`, as the last element of `Dfe` or `Event` in the e-Fatura
  namespace (enveloped), or as the first of exactly two elements of
  `internally-detached`, followed by the `Dfe` or `Event` it signs (internally
  detached). Any other element beside them is refused;
- exactly one `SignedInfo`, `SignatureValue`, `KeyInfo` and `Object`, in that
  order; `SignedInfo` holds `CanonicalizationMethod`, `SignatureMethod` and the
  references; each reference holds optional `Transforms`, then one
  `DigestMethod` and one `DigestValue`; `KeyInfo` holds one `X509Data` with one
  `X509Certificate`; `Object` holds one `QualifyingProperties` with one
  `SignedProperties`. Anything else is `signature.structure_unexpected`;
- inclusive C14N 1.0 for `SignedInfo`, `rsa-sha256` for the signature and
  SHA-256 for every digest;
- two references: the `Id` of the signed root, without a `Type`, and
  `SignedProperties` with its XAdES `Type`, each `Id` held by exactly one
  element of the document. The signer writes them in that order; the reverse
  order is accepted, since each reference is identified by its `Type` and checked
  as strictly as before;
- for the signed root, `enveloped-signature` optionally followed by inclusive
  C14N in the enveloped profile, and no transform or inclusive C14N alone in the
  detached profile; for `SignedProperties`, no transform or inclusive C14N alone.

`DigestValue` and the `CertDigest` value may carry leading or trailing
whitespace, which is trimmed; whitespace inside them fails the comparison. The
base64 of `SignatureValue` and `X509Certificate` may also be wrapped across
lines, as other signers write certificates wrapped at 64 or 76 columns.

Each reference digest is recomputed, the `SignatureValue` is verified against
the RSA key of the `X509Certificate` in `KeyInfo`, and the `CertDigest` of the
signing certificate must be the SHA-256 of that certificate.
The `enveloped-signature` transform is applied by canonicalizing a copy of the
document from which the `ds:Signature` was removed, and every element is
canonicalized as a standalone document that carries its in-scope namespaces and
inherited `xml:` attributes. The result is byte for byte the C14N of the
transform's node-set, at a cost that grows with the size of the document: a
signed document of 1 000 lines verifies in a fraction of a second.

`Signing\SignatureVerification` carries `valid`, the `failures` (a list of
`Enums\SignatureFailure`, each with a stable `code()` such as
`signature.digest_mismatch`), the detected `profile`, and the subject, decimal
serial number and SHA-256 digest of the certificate in `KeyInfo`. Nothing private
is read or returned. The subject is written as RFC 4514 text, with every C0 and C1
control character escaped as `\XX` per UTF-8 byte, so a crafted name cannot
drive a terminal or a log. A certificate whose DER holds anything after the
certificate, or a length the input cannot hold, is `signature.certificate_invalid`.

| Failure | When |
| --- | --- |
| `signature.missing` | The document has no `ds:Signature` |
| `signature.multiple` | It has more than one |
| `signature.placement` | The signature is not where either profile puts it, or other elements sit beside it or the signed document |
| `signature.structure_unexpected` | The signature does not have exactly the XMLDSig and XAdES elements listed above |
| `signature.algorithm_unsupported` | A canonicalization, signature, digest or transform algorithm the signer never writes |
| `signature.reference_unexpected` | References other than the two above, or an `Id` that is missing or used twice |
| `signature.digest_mismatch` | A reference digest does not match the signed content or properties |
| `signature.certificate_invalid` | `KeyInfo` holds no readable certificate |
| `signature.key_unsupported` | The certificate key is not RSA |
| `signature.certificate_mismatch` | `CertDigest` is not the SHA-256 of the `KeyInfo` certificate |
| `signature.value_invalid` | `SignatureValue` does not verify against that certificate |

A valid result proves that the document was not changed since it was signed by
the holder of the key in `KeyInfo`. It does not prove who that holder is: the
certificate chain is not verified against ICP-CV or any other authority. Use
`efatura.certificates.ca_bundle_path` when loading your own credentials for that
check (see [ICP-CV and the CA bundle](#icp-cv-and-the-ca-bundle)).

### From the console

`php artisan efatura:validate <path>` validates a signed file against the XSD and
runs `VerifyXmlSignatureAction`, without submitting or storing anything. Its
options, JSON output and exit codes are described in
[console commands](15-console.md).

---

Previous: [Document numbers and sequences](06-sequences.md) · [Index](00-index.md) · Next: [Packaging](08-packaging.md)
