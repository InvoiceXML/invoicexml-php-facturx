<?php

declare(strict_types=1);

namespace InvoiceXml\FacturX\Tests;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvoiceXml\FacturX\ApiException;
use InvoiceXml\FacturX\Client;
use InvoiceXml\FacturX\File;
use InvoiceXml\FacturX\TooManyRequestsException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class ClientTest extends TestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    /** @var list<int> */
    private array $sleeps = [];

    private function client(Response ...$responses): Client
    {
        $this->history = [];
        $this->sleeps = [];
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));

        return new Client(
            'test-key',
            new GuzzleClient(['handler' => $stack]),
            sleep: function (int $seconds): void {
                $this->sleeps[] = $seconds;
            },
        );
    }

    private function lastRequest(): RequestInterface
    {
        return $this->history[array_key_last($this->history)]['request'];
    }

    /** @return array<string, mixed> */
    private static function invoice(): array
    {
        return [
            'invoiceNumber' => 'FA-2026-0142',
            'issueDate' => '2026-05-17',
            'currency' => 'EUR',
            'seller' => ['name' => 'Atelier Lumière SARL', 'vatIdentifier' => 'FR12345678901'],
            'buyer' => ['name' => 'Globex SAS'],
            'lines' => [['quantity' => 2, 'priceDetails' => ['netPrice' => 450], 'vatInformation' => ['rate' => 20], 'item' => ['name' => 'Conseil']]],
        ];
    }

    private static function pdfResponse(string $name = 'invoice-facturx-FA-1.pdf'): Response
    {
        return new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$name}\"; filename*=UTF-8''" . rawurlencode($name),
        ], '%PDF-1.7 test');
    }

    /** @param array<string, mixed> $body */
    private static function jsonResponse(array $body, int $status = 200, array $headers = []): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'] + $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private static function email(): array
    {
        return [
            'from' => 'facturation@atelier-lumiere.example',
            'to' => 'compta@globex.example',
            'fromName' => 'Atelier Lumière',
            'cc' => ['anna@globex.example', 'ben@globex.example'],
            'bcc' => ['archive@atelier-lumiere.example'],
            'replyTo' => 'contact@atelier-lumiere.example',
            'subject' => 'Votre facture',
            'message' => "Bonjour Anna,\n\nvotre facture est jointe.",
        ];
    }

    private static function acceptedResponse(): Response
    {
        return self::jsonResponse(['status' => 'accepted', 'messageId' => 'msg-123']);
    }

    /**
     * Runs $call and returns the E_USER_DEPRECATED messages it raised, @-silenced ones included.
     *
     * @return list<string>
     */
    private static function deprecations(callable $call): array
    {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;

            return true;
        }, E_USER_DEPRECATED);

        try {
            $call();
        } finally {
            restore_error_handler();
        }

        return $messages;
    }

    /** @return array<string, mixed> The paymentDetails of the last request's invoice. */
    private function sentPaymentDetails(): array
    {
        return json_decode((string) $this->lastRequest()->getBody(), true)['invoice']['paymentDetails'];
    }

    public function testCreateFacturxPostsEnvelopeAndReturnsPdf(): void
    {
        $client = $this->client(self::pdfResponse());

        $file = $client->createFacturx(self::invoice(), ['language' => 'fr', 'rules' => ['br-fr']]);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/facturx', (string) $request->getUri());
        self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['language' => 'fr', 'rules' => ['br-fr']]],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('%PDF-1.7 test', $file->contents);
        self::assertSame('invoice-facturx-FA-1.pdf', $file->filename);
        self::assertSame('application/pdf', $file->contentType);
    }

    public function testCreateOmitsOptionsWhenEmpty(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'));

        $file = $client->createFacturx(self::invoice());

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
        self::assertSame('invoice-facturx.pdf', $file->filename);
    }

    public function testPaymentAccountsAreSentAsGivenWithoutDeprecation(): void
    {
        $accounts = [
            ['paymentAccountIdentifier' => 'FR7630006000011234567890189', 'paymentAccountName' => 'Atelier Lumière SARL', 'bic' => 'AGRIFRPP'],
            ['paymentAccountIdentifier' => 'FR7610107001011234567890129'],
        ];
        $client = $this->client(self::pdfResponse());

        $deprecations = self::deprecations(fn () => $client->createFacturx(self::invoice() + ['paymentDetails' => ['paymentAccounts' => $accounts]]));

        self::assertSame(['paymentAccounts' => $accounts], $this->sentPaymentDetails());
        self::assertSame([], $deprecations);
    }

    public function testDeprecatedAccountKeysAreSentAsTheFirstPaymentAccount(): void
    {
        $client = $this->client(self::pdfResponse());
        $invoice = self::invoice() + ['paymentDetails' => [
            'paymentMeansCode' => 58,
            'paymentAccountIdentifier' => 'FR7630006000011234567890189',
            'paymentAccountName' => 'Atelier Lumière SARL',
            'bic' => 'AGRIFRPP',
        ]];

        $deprecations = self::deprecations(fn () => $client->createFacturx($invoice));

        self::assertSame([
            'paymentMeansCode' => 58,
            'paymentAccounts' => [['paymentAccountIdentifier' => 'FR7630006000011234567890189', 'paymentAccountName' => 'Atelier Lumière SARL', 'bic' => 'AGRIFRPP']],
        ], $this->sentPaymentDetails());
        self::assertCount(1, $deprecations);
        self::assertStringContainsString('use paymentAccounts[0]', $deprecations[0]);
    }

    public function testDeprecatedAccountKeysOverwriteTheFirstOfTheGivenPaymentAccounts(): void
    {
        $client = $this->client(self::acceptedResponse());
        $invoice = self::invoice() + ['paymentDetails' => [
            'paymentAccounts' => [
                ['paymentAccountIdentifier' => 'FR7610107001011234567890129', 'paymentAccountName' => 'Compte principal'],
                ['paymentAccountIdentifier' => 'FR7630004000031234567890143'],
            ],
            'bic' => 'AGRIFRPP',
            'paymentAccountIdentifier' => 'FR7630006000011234567890189',
        ]];

        $deprecations = self::deprecations(fn () => $client->emailFacturx($invoice, self::email()));

        self::assertSame(['paymentAccounts' => [
            ['paymentAccountIdentifier' => 'FR7630006000011234567890189', 'paymentAccountName' => 'Compte principal', 'bic' => 'AGRIFRPP'],
            ['paymentAccountIdentifier' => 'FR7630004000031234567890143'],
        ]], $this->sentPaymentDetails());
        self::assertCount(1, $deprecations);
    }

    public function testNullDeprecatedAccountKeyCreatesNoPaymentAccount(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $deprecations = self::deprecations(fn () => $client->createCii(self::invoice() + ['paymentDetails' => ['paymentMeansCode' => 30, 'bic' => null]]));

        self::assertSame(['paymentMeansCode' => 30], $this->sentPaymentDetails());
        self::assertCount(1, $deprecations);
    }

    public function testPaymentDetailsWithOnlyANullDeprecatedAccountKeyAreNotSent(): void
    {
        $client = $this->client(self::pdfResponse());

        self::deprecations(fn () => $client->createFacturx(self::invoice() + ['paymentDetails' => ['paymentAccountIdentifier' => null]]));

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
    }

    public function testCreateCiiPostsEnvelopeAndReturnsXml(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="invoice-cii-FA-2026-0142.xml"',
        ], '<rsm:CrossIndustryInvoice/>'));

        $file = $client->createCii(self::invoice(), ['language' => 'fr', 'rules' => ['br-fr']]);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/cii', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['language' => 'fr', 'rules' => ['br-fr']]],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('<rsm:CrossIndustryInvoice/>', $file->contents);
        self::assertSame('invoice-cii-FA-2026-0142.xml', $file->filename);
        self::assertSame('application/xml', $file->contentType);
    }

    public function testCreateCiiOmitsOptionsWhenEmpty(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<rsm:CrossIndustryInvoice/>'));

        $file = $client->createCii(self::invoice());

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
        self::assertSame('invoice-cii.xml', $file->filename);
    }

    public function testCreatedCiiGoesStraightIntoEmbedFacturx(): void
    {
        $client = $this->client(
            new Response(200, ['Content-Type' => 'application/xml', 'Content-Disposition' => 'attachment; filename="invoice-cii-FA-1.xml"'], '<rsm:CrossIndustryInvoice/>'),
            self::pdfResponse(),
        );

        $xml = $client->createCii(self::invoice());
        $client->embedFacturx(new File('%PDF-1.7 visual', 'layout.pdf'), $xml);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/embed/facturx', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString("name=\"xml\"; filename=\"invoice-cii-FA-1.xml\"\r\nContent-Type: application/xml\r\n\r\n<rsm:CrossIndustryInvoice/>\r\n", $body);
    }

    public function testRejectedCreateCiiThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'errorCode' => 4001,
            'errors' => [['rule' => 'BR-FR-12', 'layer' => 'cius', 'line' => null, 'message' => 'Le SIREN du vendeur est absent.', 'fields' => ['seller.legalRegistrationIdentifier'], 'raw' => null]],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->createCii(self::invoice(), ['rules' => ['br-fr']]);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertSame('BR-FR-12', $e->errors[0]->rule);
            self::assertSame(['seller.legalRegistrationIdentifier'], $e->errors[0]->fields);
        }
    }

    public function testCreateUblPostsEnvelopeAndReturnsXml(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/xml; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="invoice-ubl-FA-2026-0142.xml"',
        ], '<Invoice/>'));

        $file = $client->createUbl(self::invoice(), ['profile' => 'peppol-bis-3', 'language' => 'fr', 'rules' => ['br-fr']]);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/ubl', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['profile' => 'peppol-bis-3', 'language' => 'fr', 'rules' => ['br-fr']]],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('<Invoice/>', $file->contents);
        self::assertSame('invoice-ubl-FA-2026-0142.xml', $file->filename);
        self::assertSame('application/xml', $file->contentType);
    }

    public function testCreateUblOmitsOptionsWhenEmpty(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

        $file = $client->createUbl(self::invoice());

        self::assertSame(['invoice' => self::invoice()], json_decode((string) $this->lastRequest()->getBody(), true));
        self::assertSame('invoice-ubl.xml', $file->filename);
    }

    public function testRejectedCreateUblThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'errorCode' => 4001,
            'errors' => [['rule' => 'PEPPOL-EN16931-R010', 'layer' => 'cius', 'line' => null, 'message' => 'Buyer electronic address must be provided.', 'fields' => ['buyer.electronicAddress'], 'raw' => null]],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->createUbl(self::invoice(), ['profile' => 'peppol-bis-3']);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertSame('PEPPOL-EN16931-R010', $e->errors[0]->rule);
            self::assertSame(['buyer.electronicAddress'], $e->errors[0]->fields);
        }
    }

    public function testRejectedCreateThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'detail' => 'The generated invoice violates 1 rule.',
            'valid' => false,
            'errorCode' => 4001,
            'errors' => [[
                'rule' => 'BR-CO-15',
                'layer' => 'en16931',
                'line' => 40,
                'message' => 'Total with VAT does not match.',
                'fields' => ['totals.invoiceTotalWithVat'],
                'raw' => '[BR-CO-15] ...',
            ]],
            'warnings' => [],
        ], 400));

        try {
            $client->createFacturx(self::invoice());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4001, $e->errorCode);
            self::assertCount(1, $e->errors);
            self::assertSame('BR-CO-15', $e->errors[0]->rule);
            self::assertSame('en16931', $e->errors[0]->layer);
            self::assertSame(['totals.invoiceTotalWithVat'], $e->errors[0]->fields);
        }
    }

    public function testValidateFacturxUploadsMultipartAndMapsResult(): void
    {
        $client = $this->client(self::jsonResponse([
            'valid' => true,
            'detail' => 'Valid.',
            'data' => ['hasEmbeddedXml' => true, 'schemaValid' => true, 'schematronValid' => true, 'profile' => 'en16931'],
            'errors' => [],
            'warnings' => [['rule' => 'PROFILE', 'layer' => null, 'line' => null, 'message' => 'Advisory.', 'fields' => [], 'raw' => null]],
            'report' => [['name' => 'Invoice number', 'path' => 'invoiceNumber', 'value' => 'FA-1', 'isValid' => true, 'errors' => [], 'warnings' => []]],
        ]));

        $result = $client->validateFacturx(new File('%PDF-1.7 bytes', 'facture.pdf'));

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('https://api.invoicexml.com/v1/validate/facturx', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Content-Disposition: form-data; name="file"; filename="facture.pdf"', $body);
        self::assertStringContainsString('Content-Type: application/pdf', $body);
        self::assertStringNotContainsString('name="rules"', $body);

        self::assertTrue($result->valid);
        self::assertSame('en16931', $result->data['profile']);
        self::assertSame([], $result->errors);
        self::assertSame('PROFILE', $result->warnings[0]->rule);
        self::assertSame('invoiceNumber', $result->report[0]['path']);
    }

    public function testValidateFacturxMapsPdfAFailure(): void
    {
        $client = $this->client(self::jsonResponse([
            'valid' => false,
            'detail' => 'The embedded XML is valid, but the PDF is not a valid PDF/A-3 document.',
            'data' => ['hasEmbeddedXml' => true, 'pdfaValid' => false, 'schemaValid' => true, 'schematronValid' => true, 'profile' => 'en16931'],
            'errors' => [[
                'rule' => 'PDFA-6.3.2-2',
                'layer' => 'pdfa',
                'line' => null,
                'message' => 'If present, the F key\'s Print flag bit shall be set to 1.',
                'fields' => [],
                'raw' => '[PDFA-6.3.2-2] PDFA: ISO 19005-3:2012, clause 6.3.2, test 2, 1 failed check',
            ]],
            'warnings' => [],
        ]));

        $result = $client->validateFacturx(new File('%PDF-1.7 bytes', 'facture.pdf'));

        self::assertFalse($result->valid);
        self::assertFalse($result->data['pdfaValid']);
        self::assertTrue($result->data['schemaValid']);
        self::assertCount(1, $result->errors);
        self::assertSame('PDFA-6.3.2-2', $result->errors[0]->rule);
        self::assertSame('pdfa', $result->errors[0]->layer);
        self::assertSame([], $result->errors[0]->fields);
    }

    public function testValidateFacturxSendsEachRuleAsRepeatedField(): void
    {
        $client = $this->client(self::jsonResponse(['valid' => false, 'errors' => [], 'warnings' => []]));

        $client->validateFacturx(new File('%PDF', 'f.pdf'), ['br-fr', 'other']);

        $body = (string) $this->lastRequest()->getBody();
        self::assertStringContainsString("name=\"rules\"\r\n\r\nbr-fr\r\n", $body);
        self::assertStringContainsString("name=\"rules\"\r\n\r\nother\r\n", $body);
    }

    public function testValidateFacturxReadsFileFromPath(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ixml') . '.pdf';
        file_put_contents($path, '%PDF-1.7');

        try {
            $client = $this->client(self::jsonResponse(['valid' => true, 'errors' => [], 'warnings' => []]));
            $client->validateFacturx($path);
        } finally {
            unlink($path);
        }

        self::assertStringContainsString('filename="' . basename($path) . '"', (string) $this->lastRequest()->getBody());
    }

    public function testEmbedFacturxSendsPartsRulesAndSkipValidation(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->embedFacturx(new File('%PDF-1.7 visual', 'visual.pdf'), new File('<rsm:CrossIndustryInvoice/>', 'factur-x.xml'), true, ['br-fr']);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/embed/facturx', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="pdf"; filename="visual.pdf"', $body);
        self::assertStringContainsString('name="xml"; filename="factur-x.xml"', $body);
        self::assertStringContainsString("name=\"skipValidation\"\r\n\r\ntrue", $body);
        self::assertStringContainsString("name=\"rules\"\r\n\r\nbr-fr", $body);
    }

    public function testEmbedFacturxDefaultsSendNoOptionalFields(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->embedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'));

        $body = (string) $this->lastRequest()->getBody();
        self::assertStringNotContainsString('skipValidation', $body);
        self::assertStringNotContainsString('name="rules"', $body);
    }

    public function testEmailFacturxPostsEnvelopeAndReturnsMessageId(): void
    {
        $client = $this->client(self::acceptedResponse());

        $result = $client->emailFacturx(self::invoice(), self::email(), ['language' => 'fr', 'rules' => ['br-fr']]);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/create/facturx/email', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['invoice' => self::invoice(), 'options' => ['language' => 'fr', 'rules' => ['br-fr']], 'email' => self::email()],
            json_decode((string) $request->getBody(), true),
        );

        self::assertSame('accepted', $result->status);
        self::assertSame('msg-123', $result->messageId);
        self::assertSame(['status' => 'accepted', 'messageId' => 'msg-123'], $result->body);
    }

    public function testEmailOmitsOptionsAndUnsetEmailFields(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailFacturx(self::invoice(), [
            'from' => 'facturation@atelier-lumiere.example',
            'to' => 'compta@globex.example',
            'fromName' => null,
            'cc' => [],
            'subject' => '',
        ]);

        self::assertSame(
            ['invoice' => self::invoice(), 'email' => ['from' => 'facturation@atelier-lumiere.example', 'to' => 'compta@globex.example']],
            json_decode((string) $this->lastRequest()->getBody(), true),
        );
    }

    public function testEmailEmbeddedFacturxSendsPartsRulesAndEmailFields(): void
    {
        $client = $this->client(self::acceptedResponse());

        $result = $client->emailEmbeddedFacturx(new File('%PDF-1.7 visual', 'visual.pdf'), new File('<rsm:CrossIndustryInvoice/>', 'factur-x.xml'), self::email(), ['br-fr']);

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('https://api.invoicexml.com/v1/embed/facturx/email', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString('name="pdf"; filename="visual.pdf"', $body);
        self::assertStringContainsString('name="xml"; filename="factur-x.xml"', $body);
        self::assertStringContainsString("name=\"rules\"\r\n\r\nbr-fr\r\n", $body);
        self::assertStringContainsString("name=\"email.from\"\r\n\r\nfacturation@atelier-lumiere.example\r\n", $body);
        self::assertStringContainsString("name=\"email.fromName\"\r\n\r\nAtelier Lumière\r\n", $body);
        self::assertStringContainsString("name=\"email.to\"\r\n\r\ncompta@globex.example\r\n", $body);
        self::assertStringContainsString("name=\"email.replyTo\"\r\n\r\ncontact@atelier-lumiere.example\r\n", $body);
        self::assertStringContainsString("name=\"email.subject\"\r\n\r\nVotre facture\r\n", $body);
        self::assertStringContainsString("name=\"email.message\"\r\n\r\nBonjour Anna,\n\nvotre facture est jointe.\r\n", $body);
        self::assertStringNotContainsString('skipValidation', $body);

        self::assertSame('accepted', $result->status);
        self::assertSame('msg-123', $result->messageId);
    }

    public function testEmailEmbeddedFacturxSendsOneFormPartPerCopyAddress(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), self::email());

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(2, substr_count($body, 'name="email.cc"'));
        self::assertSame(1, substr_count($body, 'name="email.bcc"'));
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nanna@globex.example\r\n", $body);
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nben@globex.example\r\n", $body);
        self::assertStringContainsString("name=\"email.bcc\"\r\n\r\narchive@atelier-lumiere.example\r\n", $body);
        self::assertStringNotContainsString('email.cc[', $body);
    }

    public function testEmailEmbeddedFacturxOmitsUnsetFieldsAndRules(): void
    {
        $client = $this->client(self::acceptedResponse());

        $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), [
            'from' => 'facturation@atelier-lumiere.example',
            'to' => 'compta@globex.example',
            'fromName' => null,
            'cc' => [],
            'subject' => '',
        ]);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(2, substr_count($body, 'name="email.'));
        self::assertStringContainsString('name="email.from"', $body);
        self::assertStringContainsString('name="email.to"', $body);
        self::assertStringNotContainsString('name="rules"', $body);
    }

    public function testEmailDomainNotVerifiedThrows(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Sender domain not verified',
            'status' => 400,
            'detail' => 'The domain atelier-lumiere.example has not finished verification.',
            'errorCode' => 4022,
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->emailFacturx(self::invoice(), self::email());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4022, $e->errorCode);
            self::assertSame('Sender domain not verified', $e->title);
        }

        self::assertCount(1, $this->history);
    }

    public function testEmailRetriesAfter429WithTheSameBody(): void
    {
        $client = $this->client(
            self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '7']),
            self::acceptedResponse(),
        );

        $result = $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), self::email());

        self::assertSame([7], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame(
            (string) $this->history[0]['request']->getBody(),
            (string) $this->history[1]['request']->getBody(),
        );
        self::assertSame('msg-123', $result->messageId);
    }

    public function testEmailIsNotResentAfterServerError(): void
    {
        $client = $this->client(
            self::jsonResponse(['title' => 'Service Unavailable', 'status' => 503, 'errorCode' => 4023], 503),
            self::acceptedResponse(),
        );

        try {
            $client->emailFacturx(self::invoice(), self::email());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(503, $e->statusCode);
        }

        self::assertCount(1, $this->history);
        self::assertSame([], $this->sleeps);
    }

    public function testEmailRefusesAListInASingleValueFieldOnBothRouteTypes(): void
    {
        $client = $this->client();

        foreach (['from', 'fromName', 'to', 'replyTo', 'subject', 'message'] as $field) {
            $email = [$field => ['un@atelier.example', 'deux@atelier.example']] + self::email();
            $sends = [
                static fn () => $client->emailFacturx(self::invoice(), $email),
                static fn () => $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email),
            ];

            foreach ($sends as $send) {
                try {
                    $send();
                    self::fail('Expected InvalidArgumentException');
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString("email.{$field}", $e->getMessage());
                }
            }
        }

        self::assertCount(0, $this->history);
    }

    public function testEmailDropsBlankCopyAddressesOnBothRouteTypes(): void
    {
        $email = [
            'from' => 'factures@atelier.example',
            'to' => 'compta@globex.example',
            'cc' => [' ', ' anne@globex.example '],
            'bcc' => [''],
        ];
        $client = $this->client(self::acceptedResponse(), self::acceptedResponse());

        $client->emailFacturx(self::invoice(), $email);
        $sent = json_decode((string) $this->lastRequest()->getBody(), true);
        self::assertSame(
            ['from' => 'factures@atelier.example', 'to' => 'compta@globex.example', 'cc' => ['anne@globex.example']],
            $sent['email'],
        );

        $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email);
        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(1, substr_count($body, 'name="email.cc"'));
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nanne@globex.example\r\n", $body);
        self::assertStringNotContainsString('name="email.bcc"', $body);
    }

    public function testEmailTurnsASingleCopyAddressIntoAListOnBothRouteTypes(): void
    {
        $email = ['from' => 'factures@atelier.example', 'to' => 'compta@globex.example', 'cc' => 'anne@globex.example'];
        $client = $this->client(self::acceptedResponse(), self::acceptedResponse());

        $client->emailFacturx(self::invoice(), $email);
        $sent = json_decode((string) $this->lastRequest()->getBody(), true);
        self::assertSame(['anne@globex.example'], $sent['email']['cc']);

        $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email);
        $body = (string) $this->lastRequest()->getBody();
        self::assertSame(1, substr_count($body, 'name="email.cc"'));
        self::assertStringContainsString("name=\"email.cc\"\r\n\r\nanne@globex.example\r\n", $body);
    }

    public function testEmailRefusesTextThatIsNotValidUtf8OnBothRouteTypes(): void
    {
        $client = $this->client();
        $emails = [
            ['subject' => "Facture \xE9mise en f\xE9vrier"] + self::email(),
            ['cc' => ["ren\xE9e@globex.example"]] + self::email(),
        ];

        foreach ($emails as $email) {
            $sends = [
                static fn () => $client->emailFacturx(self::invoice(), $email),
                static fn () => $client->emailEmbeddedFacturx(new File('%PDF', 'a.pdf'), new File('<x/>', 'a.xml'), $email),
            ];

            foreach ($sends as $send) {
                try {
                    $send();
                    self::fail('Expected InvalidArgumentException');
                } catch (\InvalidArgumentException $e) {
                    self::assertStringContainsString('UTF-8', $e->getMessage());
                }
            }
        }

        self::assertCount(0, $this->history);
    }

    public function testRenderXmlPostsToItsRouteWithEveryOption(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'));

        $file = $client->renderXmlToPdf(new File('<rsm:CrossIndustryInvoice/>', 'c.xml'), 'fr', 'https://example.com/logo.png', true);

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/render/xml/to/pdf', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="c.xml"', $body);
        self::assertStringContainsString("name=\"language\"\r\n\r\nfr\r\n", $body);
        self::assertStringContainsString("name=\"logoUrl\"\r\n\r\nhttps://example.com/logo.png\r\n", $body);
        self::assertStringContainsString("name=\"includeQrCode\"\r\n\r\ntrue\r\n", $body);
        self::assertSame('invoice.pdf', $file->filename);
        self::assertSame('application/pdf', $file->contentType);
    }

    public function testRenderXmlTakesAUblXmlOnTheSameRoute(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'));

        $client->renderXmlToPdf(new File('<Invoice/>', 'ubl.xml'));

        self::assertSame('https://api.invoicexml.com/v1/render/xml/to/pdf', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="ubl.xml"', (string) $this->lastRequest()->getBody());
    }

    public function testRenderXmlSendsQrCodeFalseAsText(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'));

        $client->renderXmlToPdf(new File('<rsm:CrossIndustryInvoice/>', 'c.xml'), includeQrCode: false);

        self::assertStringContainsString("name=\"includeQrCode\"\r\n\r\nfalse\r\n", (string) $this->lastRequest()->getBody());
    }

    public function testRenderXmlOmitsUnsetOptions(): void
    {
        $client = $this->client(self::pdfResponse('invoice.pdf'));

        $client->renderXmlToPdf(new File('<rsm:CrossIndustryInvoice/>', 'c.xml'));

        self::assertSame(1, substr_count((string) $this->lastRequest()->getBody(), 'form-data; name="'));
    }

    public function testConvertFromFacturxPostsTheFileAndReturnsTheXml(): void
    {
        $routes = [
            'convertFacturxToUbl' => 'facturx/to/ubl',
            'convertFacturxToCii' => 'facturx/to/cii',
        ];

        foreach ($routes as $method => $route) {
            $client = $this->client(new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'));

            $file = $client->{$method}(new File('%PDF', 'in.pdf'), validationLanguage: 'fr');

            $body = (string) $this->lastRequest()->getBody();
            self::assertSame("https://api.invoicexml.com/v1/convert/{$route}", (string) $this->lastRequest()->getUri());
            self::assertStringContainsString('name="file"; filename="in.pdf"', $body);
            self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nfr\r\n", $body);
            self::assertStringNotContainsString('name="language"', $body);
            self::assertSame('<Invoice/>', $file->contents);
            self::assertSame('application/xml', $file->contentType);
        }
    }

    public function testConvertToFacturxSendsLanguageAndValidationLanguage(): void
    {
        $routes = [
            'convertCiiToFacturx' => 'cii/to/facturx',
            'convertUblToFacturx' => 'ubl/to/facturx',
            'convertXrechnungToFacturx' => 'xrechnung/to/facturx',
        ];

        foreach ($routes as $method => $route) {
            $client = $this->client(self::pdfResponse());

            $file = $client->{$method}(new File('<in/>', 'in.xml'), 'fr', 'de');

            $body = (string) $this->lastRequest()->getBody();
            self::assertSame("https://api.invoicexml.com/v1/convert/{$route}", (string) $this->lastRequest()->getUri());
            self::assertStringContainsString("name=\"language\"\r\n\r\nfr\r\n", $body);
            self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nde\r\n", $body);
            self::assertSame('invoice-facturx-FA-1.pdf', $file->filename);
        }
    }

    public function testConvertOmitsUnsetOptions(): void
    {
        $sends = [
            static fn (Client $client) => $client->convertFacturxToUbl(new File('%PDF', 'a.pdf')),
            static fn (Client $client) => $client->convertCiiToFacturx(new File('<x/>', 'a.xml')),
        ];

        foreach ($sends as $send) {
            $client = $this->client(self::pdfResponse());

            $send($client);

            self::assertSame(1, substr_count((string) $this->lastRequest()->getBody(), 'form-data; name="'));
        }
    }

    public function testConvertUsesAFallbackFilenameWithoutContentDisposition(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/pdf'], '%PDF'));

        self::assertSame('invoice-facturx.pdf', $client->convertUblToFacturx(new File('<x/>', 'a.xml'))->filename);
    }

    public function testFailedConversionThrowsWithFindings(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invoice validation failed',
            'status' => 400,
            'errorCode' => 4002,
            'errors' => [['rule' => 'BR-CO-15', 'layer' => 'en16931', 'line' => null, 'message' => 'Le total est incorrect.', 'fields' => ['totals.amountDueForPayment'], 'raw' => null]],
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->convertCiiToFacturx(new File('<x/>', 'a.xml'), validationLanguage: 'fr');
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4002, $e->errorCode);
            self::assertSame('BR-CO-15', $e->errors[0]->rule);
        }
    }

    public function testValidateFacturxReportReturnsPdfAndValidVerdict(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="in-report.pdf"',
            'X-Invoice-Valid' => 'true',
        ], '%PDF-1.7 report'));

        $report = $client->validateFacturxReport(new File('%PDF', 'in.pdf'), ['br-fr', 'other'], 'fr');

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/validate/facturx/report', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="in.pdf"', $body);
        self::assertSame(2, substr_count($body, 'form-data; name="rules"'));
        self::assertStringContainsString("name=\"rules\"\r\n\r\nbr-fr\r\n", $body);
        self::assertStringContainsString("name=\"rules\"\r\n\r\nother\r\n", $body);
        self::assertStringNotContainsString('rules[', $body);
        self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nfr\r\n", $body);
        self::assertTrue($report->valid);
        self::assertSame('%PDF-1.7 report', $report->file->contents);
        self::assertSame('in-report.pdf', $report->file->filename);
        self::assertSame('application/pdf', $report->file->contentType);
    }

    public function testValidateFacturxReportReturnsFailedVerdictAsResult(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/pdf', 'X-Invoice-Valid' => 'false'], '%PDF-1.7 report'));

        $report = $client->validateFacturxReport(new File('%PDF', 'in.pdf'));

        self::assertSame(1, substr_count((string) $this->lastRequest()->getBody(), 'form-data; name="'));
        self::assertFalse($report->valid);
        self::assertSame('%PDF-1.7 report', $report->file->contents);
        self::assertSame('validation-report.pdf', $report->file->filename);
    }

    public function testValidateFacturxReportWithoutVerdictHeaderHasNullValid(): void
    {
        $client = $this->client(new Response(200, ['Content-Type' => 'application/pdf'], '%PDF-1.7 report'));

        $report = $client->validateFacturxReport(new File('%PDF', 'in.pdf'));

        self::assertNull($report->valid);
        self::assertSame('%PDF-1.7 report', $report->file->contents);
    }

    public function testValidateFacturxReportWithMalformedFileThrows(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invalid file',
            'status' => 400,
            'detail' => 'The uploaded file is not a readable PDF.',
            'errorCode' => 4007,
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->validateFacturxReport(new File('not a pdf', 'in.pdf'));
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4007, $e->errorCode);
            self::assertSame('Invalid file', $e->title);
        }
    }

    public function testTransformToFacturxSendsEveryOption(): void
    {
        $client = $this->client(self::pdfResponse());

        $file = $client->transformToFacturx(new File('%PDF', 'scan.pdf'), 'auto', true, true, 'fr');

        $body = (string) $this->lastRequest()->getBody();
        self::assertSame('https://api.invoicexml.com/v1/transform/to/facturx', (string) $this->lastRequest()->getUri());
        self::assertStringContainsString('name="file"; filename="scan.pdf"', $body);
        self::assertStringContainsString("name=\"language\"\r\n\r\nauto\r\n", $body);
        self::assertStringContainsString("name=\"preserveOriginalPdf\"\r\n\r\ntrue\r\n", $body);
        self::assertStringContainsString("name=\"includeAdvancedProperties\"\r\n\r\ntrue\r\n", $body);
        self::assertStringContainsString("name=\"validationLanguage\"\r\n\r\nfr\r\n", $body);
        self::assertSame('invoice-facturx-FA-1.pdf', $file->filename);
    }

    public function testTransformToFacturxReallySendsIncludeAdvancedPropertiesFalse(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->transformToFacturx(new File('%PDF', 'scan.pdf'), includeAdvancedProperties: false);

        $body = (string) $this->lastRequest()->getBody();
        self::assertStringContainsString("name=\"includeAdvancedProperties\"\r\n\r\nfalse\r\n", $body);
        self::assertSame(2, substr_count($body, 'form-data; name="'));
    }

    public function testTransformToFacturxOmitsUnsetOptions(): void
    {
        $client = $this->client(self::pdfResponse());

        $client->transformToFacturx(new File('%PDF', 'scan.pdf'));

        self::assertSame(1, substr_count((string) $this->lastRequest()->getBody(), 'form-data; name="'));
    }

    public function testTransformMakesOneRequestOn429AndThrows(): void
    {
        $client = $this->client(self::jsonResponse(
            ['title' => 'Too Many Requests', 'status' => 429, 'errorCode' => 4019],
            429,
            ['Retry-After' => '3'],
        ));

        try {
            $client->transformToFacturx(new File('%PDF', 'scan.pdf'));
            self::fail('Expected TooManyRequestsException');
        } catch (TooManyRequestsException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(3, $e->retryAfter);
            self::assertSame(4019, $e->errorCode);
        }

        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->history);
        self::assertSame('https://api.invoicexml.com/v1/transform/to/facturx', (string) $this->lastRequest()->getUri());
    }

    public function testExtractJsonReturnsInvoiceEnvelope(): void
    {
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice()]));

        $result = $client->extractJson(new File('%PDF', 'in.pdf'));

        self::assertSame('https://api.invoicexml.com/v1/extract/json', (string) $this->lastRequest()->getUri());
        self::assertSame(self::invoice(), $result['invoice']);
    }

    public function testExtractJsonReturnsThePaymentAccounts(): void
    {
        $accounts = [
            ['paymentAccountIdentifier' => 'FR7630006000011234567890189', 'paymentAccountName' => 'Atelier Lumière SARL', 'bic' => 'AGRIFRPP'],
            ['paymentAccountIdentifier' => 'FR7610107001011234567890129'],
        ];
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice() + ['paymentDetails' => ['paymentMeansCode' => 58, 'paymentAccounts' => $accounts]]]));

        $result = $client->extractJson(new File('%PDF', 'in.pdf'));

        self::assertSame($accounts, $result['invoice']['paymentDetails']['paymentAccounts']);
    }

    public function testParseJsonUploadsThePdfAndMapsConfidenceAndLanguage(): void
    {
        $confidence = [
            'overall' => 0.9,
            'areas' => ['sellerIdentification' => 0.98, 'buyerIdentification' => 0.95, 'taxCalculation' => 0.9, 'lineItems' => 0.75],
        ];
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice(), 'confidence' => $confidence, 'language' => 'fr']));

        $result = $client->parseJson(new File('%PDF-1.7 scan', 'facture.pdf'));

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/parse/json', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString("name=\"file\"; filename=\"facture.pdf\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7 scan\r\n", $body);
        self::assertSame(1, substr_count($body, 'form-data; name="'));

        self::assertSame(['invoice' => self::invoice(), 'confidence' => $confidence, 'language' => 'fr'], $result);
    }

    public function testParseJsonWithoutConfidenceOrLanguageReturnsNulls(): void
    {
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice()]));

        $result = $client->parseJson(new File('%PDF', 'in.pdf'));

        self::assertSame(['invoice' => self::invoice(), 'confidence' => null, 'language' => null], $result);
    }

    public function testParseJsonReturnsWholeNumberScoresAsFloats(): void
    {
        $client = $this->client(self::jsonResponse(['invoice' => self::invoice(), 'confidence' => [
            'overall' => 1,
            'areas' => ['sellerIdentification' => 1, 'buyerIdentification' => null, 'taxCalculation' => 0, 'lineItems' => 0.5],
        ]]));

        $result = $client->parseJson(new File('%PDF', 'in.pdf'));

        self::assertSame(
            ['overall' => 1.0, 'areas' => ['sellerIdentification' => 1.0, 'buyerIdentification' => null, 'taxCalculation' => 0.0, 'lineItems' => 0.5]],
            $result['confidence'],
        );
    }

    public function testParseJsonMakesOneRequestOn429AndThrows(): void
    {
        $client = $this->client(
            self::jsonResponse(['title' => 'Too Many Requests', 'status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '3']),
            self::jsonResponse(['invoice' => self::invoice()]),
        );

        try {
            $client->parseJson(new File('%PDF', 'in.pdf'));
            self::fail('Expected TooManyRequestsException');
        } catch (TooManyRequestsException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(3, $e->retryAfter);
            self::assertSame(4019, $e->errorCode);
        }

        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->history);
    }

    public function testRefusedParseThrowsApiException(): void
    {
        $client = $this->client(self::jsonResponse([
            'title' => 'Invalid file',
            'status' => 400,
            'detail' => 'The uploaded file is not a readable PDF.',
            'errorCode' => 4007,
        ], 400, ['Content-Type' => 'application/problem+json']));

        try {
            $client->parseJson(new File('not a pdf', 'in.pdf'));
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(400, $e->statusCode);
            self::assertSame(4007, $e->errorCode);
            self::assertSame('Invalid file', $e->title);
            self::assertSame('The uploaded file is not a readable PDF.', $e->detail);
        }
    }

    public function testExtractAttachmentsReturnsZip(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="in-attachments.zip"',
        ], "PK\x03\x04"));

        $file = $client->extractAttachments(new File('%PDF', 'in.pdf'));

        self::assertSame('https://api.invoicexml.com/v1/extract/attachments', (string) $this->lastRequest()->getUri());
        self::assertSame('in-attachments.zip', $file->filename);
        self::assertSame('application/zip', $file->contentType);
    }

    public function testExtractMetaUploadsAnyFileAndReturnsTheMeta(): void
    {
        $meta = [
            'type' => 'hybrid-pdf',
            'isEInvoice' => true,
            'syntax' => 'cii',
            'profile' => 'en16931',
            'customizationId' => 'urn:cen.eu:en16931:2017',
            'validateWith' => '/v1/validate/zugferd',
            'hasAttachments' => false,
        ];
        $client = $this->client(self::jsonResponse($meta));

        $result = $client->extractMeta(new File('%PDF-1.7 hybrid', 'facture.bin'));

        $request = $this->lastRequest();
        $body = (string) $request->getBody();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.invoicexml.com/v1/extract/meta', (string) $request->getUri());
        self::assertStringStartsWith('multipart/form-data; boundary=', $request->getHeaderLine('Content-Type'));
        self::assertStringContainsString("name=\"file\"; filename=\"facture.bin\"\r\nContent-Type: application/pdf\r\n\r\n%PDF-1.7 hybrid\r\n", $body);
        self::assertSame(1, substr_count($body, 'form-data; name="'));
        self::assertSame($meta, $result);
    }

    public function testExtractMetaReturnsNullsForAFileThatIsNoEInvoice(): void
    {
        $meta = [
            'type' => 'other',
            'isEInvoice' => false,
            'syntax' => null,
            'profile' => null,
            'customizationId' => null,
            'validateWith' => null,
            'hasAttachments' => false,
        ];
        $client = $this->client(self::jsonResponse($meta));

        $result = $client->extractMeta(new File("\x89PNG\r\n", 'photo.png'));

        self::assertStringContainsString(
            "filename=\"photo.png\"\r\nContent-Type: application/octet-stream\r\n",
            (string) $this->lastRequest()->getBody(),
        );
        self::assertSame($meta, $result);
    }

    public function testExtractMetaRetriesAfter429(): void
    {
        $meta = [
            'type' => 'xml',
            'isEInvoice' => true,
            'syntax' => 'cii',
            'profile' => 'basic',
            'customizationId' => 'urn:cen.eu:en16931:2017#compliant#urn:factur-x.eu:1p0:basic',
            'validateWith' => '/v1/validate/cii',
            'hasAttachments' => true,
        ];
        $client = $this->client(
            self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '2']),
            self::jsonResponse($meta),
        );

        $result = $client->extractMeta(new File('<rsm:CrossIndustryInvoice/>', 'in.xml'));

        self::assertSame([2], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame($meta, $result);
    }

    public function testUnicodeFilenameIsDecoded(): void
    {
        $client = $this->client(new Response(200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"Facture-Lumi_re.pdf\"; filename*=UTF-8''Facture-Lumi%C3%A8re.pdf",
        ], '%PDF'));

        self::assertSame('Facture-Lumière.pdf', $client->createFacturx(self::invoice())->filename);
    }

    public function testRetriesAfter429AndHonoursRetryAfter(): void
    {
        $client = $this->client(
            self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '7']),
            self::pdfResponse(),
        );

        $file = $client->createFacturx(self::invoice());

        self::assertSame([7], $this->sleeps);
        self::assertCount(2, $this->history);
        self::assertSame(
            (string) $this->history[0]['request']->getBody(),
            (string) $this->history[1]['request']->getBody(),
        );
        self::assertSame('%PDF-1.7 test', $file->contents);
    }

    public function testRenderConvertAndReportRetryAfter429(): void
    {
        $limited = static fn (): Response => self::jsonResponse(['status' => 429, 'errorCode' => 4019], 429, ['Retry-After' => '1']);
        $client = $this->client(
            $limited(),
            self::pdfResponse(),
            $limited(),
            new Response(200, ['Content-Type' => 'application/xml'], '<Invoice/>'),
            $limited(),
            new Response(200, ['Content-Type' => 'application/pdf', 'X-Invoice-Valid' => 'true'], '%PDF-1.7 report'),
        );

        $client->renderXmlToPdf(new File('<x/>', 'a.xml'));
        $client->convertFacturxToUbl(new File('%PDF', 'a.pdf'));
        $client->validateFacturxReport(new File('%PDF', 'a.pdf'));

        self::assertSame([1, 1, 1], $this->sleeps);
        self::assertSame(
            [
                '/v1/render/xml/to/pdf',
                '/v1/render/xml/to/pdf',
                '/v1/convert/facturx/to/ubl',
                '/v1/convert/facturx/to/ubl',
                '/v1/validate/facturx/report',
                '/v1/validate/facturx/report',
            ],
            array_map(static fn (array $entry): string => $entry['request']->getUri()->getPath(), $this->history),
        );
    }

    public function testThrowsTooManyRequestsWhenRetriesAreUsedUp(): void
    {
        $limited = static fn (): Response => self::jsonResponse(
            ['title' => 'Too Many Requests', 'status' => 429, 'detail' => 'Retry later.', 'errorCode' => 4019],
            429,
            ['Retry-After' => '3'],
        );
        $client = $this->client($limited(), $limited(), $limited(), $limited());

        try {
            $client->validateFacturx(new File('%PDF', 'f.pdf'));
            self::fail('Expected TooManyRequestsException');
        } catch (TooManyRequestsException $e) {
            self::assertSame(429, $e->statusCode);
            self::assertSame(3, $e->retryAfter);
            self::assertSame(4019, $e->errorCode);
        }

        self::assertSame([3, 3, 3], $this->sleeps);
        self::assertCount(4, $this->history);
    }

    public function testRetriesCanBeDisabled(): void
    {
        $stack = HandlerStack::create(new MockHandler([self::jsonResponse(['status' => 429], 429, ['Retry-After' => '5'])]));
        $client = new Client('k', new GuzzleClient(['handler' => $stack]), maxRetries: 0);

        $this->expectException(TooManyRequestsException::class);
        $client->createFacturx(self::invoice());
    }

    public function testUnauthorizedWithNonJsonBody(): void
    {
        $client = $this->client(new Response(401, [], 'Unauthorized'));

        try {
            $client->createFacturx(self::invoice());
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(401, $e->statusCode);
            self::assertSame('Unauthorized', $e->detail);
            self::assertNull($e->errorCode);
        }
    }

    public function testCustomBaseUrl(): void
    {
        $stack = HandlerStack::create(new MockHandler([self::pdfResponse()]));
        $history = [];
        $stack->push(Middleware::history($history));
        $client = new Client('k', new GuzzleClient(['handler' => $stack]), baseUrl: 'https://staging.example.test/');

        $client->createFacturx(self::invoice());

        self::assertSame('https://staging.example.test/v1/create/facturx', (string) $history[0]['request']->getUri());
    }

    public function testEmptyApiKeyIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Client('');
    }

    public function testMissingUploadPathIsRejected(): void
    {
        $client = $this->client();

        $this->expectException(\InvalidArgumentException::class);
        $client->validateFacturx('/does/not/exist.pdf');
    }
}
