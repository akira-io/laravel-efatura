# Issuance

`IssueDocumentAction` and `IssueEventAction` take a validated document or event
to the platform answer in one call:

```php
$issued = resolve(IssueDocumentAction::class)->handle($document);

$issued->authorized();               // the entry was accepted
$issued->result->authorizationCode;  // AuthorizationCode of figure 13
$issued->result->messages;           // RemoteMessage list of a rejection
$issued->prepared;                   // PreparedDocument: number, IUD, XML, signature, ZIP
```

`IssueDocumentAction::handle($document, $isSpecimen, $profile, $iud)` and
`IssueEventAction::handle($event, $profile)` run synchronously, as the platform
does (§5.4, p.12). Call them from a job of the application when the request
must not wait; the package ships no job of its own yet.

## Flow

1. `PrepareDocumentAction` (or `PrepareEventAction`): emission context,
   credentials, number and IUD, XML, schema validation, signature and ZIP. No
   network. A reservation never happens inside a transaction on the sequence
   connection (`sequence.inside_transaction`), so no request ever runs inside it
   either. See [builders](04-builders.md#preparation) and [packaging](08-packaging.md).
2. `DocumentPrepared` (or `EventPrepared`) is dispatched synchronously, before any
   request. Store the `PreparedDocument` there: it is what a retry or a
   reconciliation needs. An exception from a listener aborts the issuance with
   `IssuanceException` (`issuance.aborted_before_submission`, with the number,
   IUD and scope in `context` and the listener failure as `previous`), and
   nothing is sent.
3. `SubmitPreparedDocumentAction` (or `SubmitPreparedEventAction`) sends the
   prepared archive through the configured [transport](09-transport.md).
4. The answer dispatches `DocumentAuthorized` or `DocumentRejected` (`EventAuthorized`
   or `EventRejected`) with the `EntryResult`. Any package exception on the way
   (a `TransportException`, an `OAuthException` while obtaining the platform token,
   a missing credential) dispatches `DocumentSubmissionFailed`
   (`EventSubmissionFailed`) with its `errorCode`, `retryable` and
   `mayHaveBeenProcessed`, then propagates. `mayHaveBeenProcessed` is true only for
   `transport.outcome_unknown`, `transport.unexpected_response` and
   `transport.response_too_large`: reconcile those. Every other failure, including
   every `oauth.*` code, happened before the document reached the PE. From here on a listener exception is
   handed to the `ExceptionHandler::report()` of the application and the result is
   still returned: a listener can never undo an authorization the platform granted.

Every event is `final readonly` and carries the prepared artifact, the entry
result or the failure code; none carries a credential.

The package stores nothing on its own. To keep the signed XML, the archive, the
answer and the DFA of an issued document on a disk, call
`StoreIssuedArtifactsAction`; see [artifact storage](14-storage.md).

## Outcomes

| Outcome | Meaning | What to do |
| --- | --- | --- |
| Authorized | The PE stored the document with its authorization code | Keep the signed XML, the authorization code and the signature time stamp |
| Rejected | The PE validated and refused it; it stored nothing (only authorized documents occupy ID-UK1/ID-UK2, p.33) | Correct the document and prepare it again with the same number and IUD (`handle($fixed, iud: $issued->prepared->iud)`), or close the number with an UDN event when the document is abandoned |
| `transport.connection_failed` | The request never left (DNS, refused, connect timeout, TLS handshake) | Resend the same `PreparedDocument` with `SubmitPreparedDocumentAction` |
| `transport.rate_limited` | 429 | Resend the same `PreparedDocument` later |
| `oauth.token_unavailable` | The token endpoint was down or did not answer, or another renewal held the lock; nothing was sent (`retryable` true) | Resend the same `PreparedDocument` later |
| `transport.unauthorized`, `transport.http_error`, `transport.payload_too_large`, `transport.missing_credentials`, `transport.repository_mismatch`, `transport.mixed_emitters`, any other `oauth.*` code | Refused before processing, or a configuration problem | Fix the credentials or the configuration, then resend the same `PreparedDocument` |
| `transport.outcome_unknown`, `transport.unexpected_response`, `transport.response_too_large` | The request may have been processed | Reconcile before anything else |

Never prepare a document again with a new number after a failure: the number and
the IUD are reserved for it.

## Reconciliation

The Manual offers no idempotency key; the IUD is unique in the platform (ID-UK1,
p.33). After an unknown outcome, look the IUD up:

```php
$reconciliation = resolve(ReconcileDocumentAction::class)->handle($prepared);

if ($reconciliation->authorized()) {
    // $reconciliation->xml holds the document the PE stored
} else {
    resolve(SubmitPreparedDocumentAction::class)->handle($prepared);
}
```

`ReconcileDocumentAction` sends `GET dfe/xml/{IUD}` (scope `cv_ef_dfe_read_iud`,
§10.3, p.70). Given the `PreparedDocument`, it takes the IUD and the self-billed
flag of its archive, so the platform driver uses the token of the buyer for a
self-billed document (see [OAuth](09-transport.md#oauth)). With only the IUD, pass
`handle($iud, selfBilled: true)` for a self-billed one. Found means authorized; not found means the PE never stored it, so
send the same `PreparedDocument` again, with the same bytes. The package reads
any 404 as not found; if that resend is then rejected because the IUD already
exists (ID-UK1, p.33), the first submission had been authorized after all:
reconcile again to obtain the stored document. A lookup that fails
is retried as a read (see [retries](09-transport.md#retries)) and otherwise throws; it
never answers not found by itself.

Events have no documented read (§10.4, only the `cv_ef_event_read` scope): after
an unknown outcome, the only remedy is to resend the same `PreparedEvent`. The
Manual does not say how the PE answers an event it already holds, so a rejection
of that resend may mean the first one succeeded. Keep both answers, and check the
target documents in the platform portal before acting on it.

## Time limits and contingency

In online mode the issue date and time may be up to 24 hours behind and one hour
ahead of the platform clock (IDT-IMO-LE/GE, p.35). A resend or a reconciliation
must therefore conclude within 24 hours of the issue time. After that, the
document must be issued in contingency (up to seven days, IDT-IMC-GE, p.35), which
the package will support in a later release. [Readiness](11-readiness.md) compares
the local clock with the platform before you start.

## Several issuers in one process

An application that issues for several companies builds one `EfaturaConfig`
per company and asks the manager for an `Issuer` bound to it. Nothing in the
container changes: the singleton configuration, the actions resolved from the
container and `Efatura::invoice()` keep working as before.

```php
use Akira\Efatura\Facades\Efatura;

$issuer = Efatura::forIssuer($config); // EfaturaManager::forIssuer(EfaturaConfig $config, ?Transport $transport = null): Issuer

$prepared = $issuer->prepare($document);
$issued   = $issuer->submit($prepared);   // or $issuer->issue($document)
$dfa      = $issuer->renderDfa($issuer->dfa($issued));
$stored   = $issuer->store($issued, $dfa);
$report   = $issuer->readiness(remote: true);
```

| Method | Delegates to |
| --- | --- |
| `config(): EfaturaConfig` | the configuration given to `forIssuer()` |
| `invoice(): DocumentBuilder`, `event(): EventBuilder` | builders bound to that configuration |
| `transport(): Transport` | the driver of that configuration, or the `$transport` given to `forIssuer()` |
| `artifacts(): ArtifactStore` | the store on that configuration's disk and path |
| `prepare(DocumentData $document, bool $isSpecimen = false, SignatureProfile $profile = SignatureProfile::Enveloped, ?string $iud = null): PreparedDocument` | `PrepareDocumentAction` |
| `submit(PreparedDocument $prepared): IssuedDocument` | `SubmitPreparedDocumentAction` |
| `issue(DocumentData $document, bool $isSpecimen = false, SignatureProfile $profile = SignatureProfile::Enveloped, ?string $iud = null): IssuedDocument` | `IssueDocumentAction` |
| `reconcile(PreparedDocument\|string $document, bool $selfBilled = false): Reconciliation` | `ReconcileDocumentAction` |
| `prepareEvent(EventData $event, SignatureProfile $profile = SignatureProfile::Enveloped): PreparedEvent` | `PrepareEventAction` |
| `submitEvent(PreparedEvent $prepared): IssuedEvent` | `SubmitPreparedEventAction` |
| `issueEvent(EventData $event, SignatureProfile $profile = SignatureProfile::Enveloped): IssuedEvent` | `IssueEventAction` |
| `authorizeSelfBilling(SelfBillingAuthorizationRequestData $request): SelfBillingAuthorization` | `RequestSelfBillingAuthorizationAction` |
| `readiness(bool $remote = false): ReadinessReport` | `CheckReadinessAction::handle($remote, $config)` |
| `dfa(IssuedDocument\|PreparedDocument $source, ?string $iuc = null): DfaData` | `BuildDfaDataAction` |
| `renderDfa(DfaData $data): RenderedDfa` | the bound `DfaRenderer` |
| `store(IssuedDocument $issued, ?RenderedDfa $dfa = null): list<StoredArtifact>` | `StoreIssuedArtifactsAction` |
| `sequenceScope(DocumentType $documentType, int $year, ?int $ledCode = null): SequenceScope` | the scope of that emitter NIF and repository; the LED defaults to `efatura.emitter.led` |
| `continueSequenceAfter(SequenceScope $scope, int $number): void` | `SequenceStore::continueAfter()` on that configuration's sequences |

Each issuer reads only its own configuration:

- the emission context (transmitter, software) and the repository come from
  `$config`, and so do the certificate and key (from a disk or from memory,
  see [signing](07-signing.md#credentials-held-in-memory));
- document numbers are reserved on `$config->database` (connection and table),
  keyed by repository, emitter NIF, year, LED and document type, so two issuers
  never share a counter, and neither do the test, homologation and production
  repositories of one issuer;
- the transport, the HTTP profiles, the OAuth client and the platform access
  tokens come from `$config`; a token is cached under a key derived from the
  issuer URL, the client ID, the transmitter NIF, the repository, the emitter
  NIF and the scopes, while the lock that guards its renewal is keyed by the
  emitter NIF alone, because the refresh token is stored per emitter NIF;
- artifacts land on `$config->storage` and DFA fonts on `$config->dfa`.

The package implementations (`DatabaseSequenceStore`, `FilesystemArtifactStore`,
`DompdfDfaRenderer`, `RefreshTokenAccessTokenProvider`) are built again for each
issuer from its configuration. An implementation the application bound in their
place (`SequenceStore`, `ArtifactStore`, `DfaRenderer`, `AccessTokenProvider`,
`CertificateLoader`) is shared by every issuer as it is, so it must tell the
issuers apart itself; the contracts already receive the emitter NIF or the IUD.
`RefreshTokenRepository` stays a single binding looked up by emitter NIF.

In tests, pass a `Testing\FakeTransport` as the second argument; binding one to
`Transport` in the container does not reach an issuer.

### Storing a prepared document

A document prepared in one process can be submitted or reconciled in another,
hours later, with the same signed bytes.
`PreparedDocument::toArray(): array<string, mixed>` returns a JSON-safe array:
the `format` (`PreparedDocument::FORMAT`, now 1), the `documentType` (the enum value, such as `FTE`), the
document as `DocumentData::toArray()`, the IUD, the unsigned XML, the signed XML
with its signature metadata, the archive with its bytes in base64, and the
`allocated` flag. `PreparedDocument::fromArray(array $stored): PreparedDocument`
rebuilds it; the document is validated again, and the archive bytes, the signed
XML and the IUD come back unchanged.

```php
$disk->put($path, json_encode($prepared->toArray(), JSON_THROW_ON_ERROR));

// later, in a job
$prepared = PreparedDocument::fromArray(json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR));
$issuer->submit($prepared);     // the same archive bytes
$issuer->reconcile($prepared);
```

A stored array of another `format`, or with a field missing or of the wrong
type, fails with `DefinitionException` (`definition.stored_preparation`) naming
the field, for instance `archive.bytes`. Store the array with the signed XML and
the archive, not instead of them: it is the only copy that can be submitted
again, so keep it until the document is authorized.

### Continuing a numbering

To carry on the numbering of a previous system, set the last number it used
before the first document of the scope:

```php
$scope = $issuer->sequenceScope(DocumentType::Invoice, 2026, ledCode: 1);
$issuer->continueSequenceAfter($scope, 1840); // the next invoice is 1841
```

`continueAfter()` is idempotent for the same number, refuses to lower a
counter and refuses to move one that already handed out numbers, see [document numbers and sequences](06-sequences.md#continuing-a-numbering).

## UDN

An unused document number event closes a number that will never be authorized:
a document abandoned after a rejection, or a number reserved by a preparation
that failed (`preparation.failed_after_allocation`, see
[sequences](06-sequences.md#gaps-udn-and-resuming)). Never issue an UDN for a number
whose outcome is unknown: reconcile it first, because the PE may hold it.

---

Previous: [Transport](09-transport.md) · [Index](00-index.md) · Next: [Readiness](11-readiness.md)
