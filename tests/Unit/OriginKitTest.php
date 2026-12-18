<?php

use Elcreator\aCloudflare\Console\ServerCommand;
use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Manager\Dashboard;
use Elcreator\aCloudflare\Origin\CertificateCheck;
use Elcreator\aCloudflare\Origin\Snippets;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

const ACF_KIT_RANGES = [
    'ipv4' => ['198.51.100.0/24', '203.0.113.0/24', '192.0.2.0/24', '100.64.0.0/10', '172.64.0.0/13'],
    'ipv6' => ['2001:db8::/32', '2001:db8:1::/48'],
    'updated' => '2026-12-01',
];

/** @return array{int, string} */
function acfKitRun(AcfTestApp $app, array $input): array
{
    $command = new ServerCommand();
    $command->setLaravel($app);
    $output = new BufferedOutput();
    $code = $command->run(new ArrayInput($input), $output);

    return [$code, $output->fetch()];
}

/** An `openssl_x509_parse()`-shaped certificate. */
function acfKitCert(string $issuerOrg, array $names, int $validTo, bool $selfSigned = false): array
{
    $subject = ['CN' => $names[0]];

    return [
        'subject' => $subject,
        'issuer' => $selfSigned ? $subject : ['O' => $issuerOrg, 'OU' => $issuerOrg === 'CloudFlare, Inc.' ? 'CloudFlare Origin SSL Certificate Authority' : 'CA', 'CN' => $issuerOrg . ' CA'],
        'validTo_time_t' => $validTo,
        'extensions' => ['subjectAltName' => implode(', ', array_map(static fn ($n) => 'DNS:' . $n, $names))],
    ];
}

beforeEach(function () {
    $this->app = acfReset();
    $this->dir = acfTempDir();
    EdgeSettings::useDir($this->dir . '/edge');
});

afterEach(function () {
    EdgeSettings::useDir(null);
});

it('puts the current ranges (the refreshed cache) into every snippet', function () {
    EdgeSettings::write(EdgeSettings::rangesFile(), ACF_KIT_RANGES, 'test');
    expect(EdgeRanges::source())->toBe('cache');

    $nginx = Snippets::render('nginx');
    $apache = Snippets::render('apache');

    foreach ([...ACF_KIT_RANGES['ipv4'], ...ACF_KIT_RANGES['ipv6']] as $cidr) {
        expect($nginx)->toContain('set_real_ip_from ' . $cidr . ';')
            ->and($apache)->toContain('RemoteIPTrustedProxy ' . $cidr);

        foreach (Snippets::FIREWALLS as $backend) {
            expect(Snippets::render('firewall', $backend))->toContain($cidr);
        }
    }

    expect($nginx)->toContain('real_ip_header CF-Connecting-IP;')
        ->toContain('ssl_reject_handshake on;')
        ->toContain('default_server')
        ->and($apache)->toContain('RemoteIPHeader CF-Connecting-IP')->toContain('not .htaccess')
        ->and(Snippets::render('aop'))->toContain('ssl_verify_client on;')->toContain(Snippets::AOP_CA_URL);
});

it('builds firewall rules for 80/443 only, with a validating refresh script and a systemd timer', function () {
    $nft = Snippets::firewall('nftables', ACF_KIT_RANGES);
    $ufw = Snippets::firewall('ufw', ACF_KIT_RANGES);
    $ipt = Snippets::firewall('iptables', ACF_KIT_RANGES);

    expect($nft)->toContain('elements = { 198.51.100.0/24, 203.0.113.0/24')
        ->toContain('tcp dport { 80, 443 } drop')
        ->toContain('iif "lo" accept')
        ->and($ufw)->toContain("ufw allow proto tcp from 2001:db8::/32 to any port 80,443 comment 'acloudflare'")
        ->and(strrpos($ufw, 'ufw deny proto tcp to any port 80,443'))->toBeGreaterThan(strrpos($ufw, 'ufw allow proto tcp from'))
        ->and($ipt)->toContain('ip6tables -A acloudflare -s 2001:db8:1::/48 -j RETURN')
        ->toContain('iptables -A acloudflare -i lo -j RETURN')
        ->toContain('--dports 80,443');

    foreach ([$nft, $ufw, $ipt] as $text) {
        expect($text)->toContain('#!/usr/bin/env bash')
            ->toContain('https://www.cloudflare.com/ips-v4')
            ->toContain('too few ranges')
            ->toContain('bad IPv4 range')
            ->toContain('OnCalendar=daily')
            ->toContain('ExecStart=' . Snippets::SCRIPT_PATH)
            ->not->toContain('__APPLY__')
            ->not->toContain('__BACKEND__')
            // The root script never reads a file the PHP user can write.
            ->not->toContain('ips.php');
    }

    expect(fn () => Snippets::render('firewall', 'pf', ACF_KIT_RANGES))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Snippets::render('caddy', null, ACF_KIT_RANGES))->toThrow(InvalidArgumentException::class);
});

it('prints snippets from cloudflare:server and writes nothing', function () {
    EdgeSettings::write(EdgeSettings::rangesFile(), ACF_KIT_RANGES, 'test');
    $before = scandir($this->dir . '/edge');

    [$code, $out] = acfKitRun($this->app, ['--nginx' => true, '--apache' => true]);
    expect($code)->toBe(0)->and($out)->toContain('set_real_ip_from 198.51.100.0/24;')->toContain('RemoteIPHeader');

    [$code, $out] = acfKitRun($this->app, ['--firewall' => null]);
    expect($code)->toBe(0)->and($out)->toContain('table inet acloudflare');

    [$code, $out] = acfKitRun($this->app, ['--firewall' => 'ufw', '--aop' => true]);
    expect($code)->toBe(0)->and($out)->toContain('ufw allow proto tcp')->toContain('ssl_verify_client');

    [$code, $out] = acfKitRun($this->app, ['--firewall' => 'pf']);
    expect($code)->toBe(1)->and($out)->toContain('nftables, ufw, iptables');

    [$code, $out] = acfKitRun($this->app, []);
    expect($code)->toBe(1)->and($out)->toContain('--nginx')
        ->and(scandir($this->dir . '/edge'))->toBe($before);
});

it('checks the origin certificate: type, expiry, host and SSL mode', function () {
    $now = 1_800_000_000;
    $year = $now + 365 * 86400;
    $check = static fn (array $cert, ?string $mode) => collect((new CertificateCheck(static fn () => $cert, $now))->check('www.example.com', $mode))->keyBy('key');

    $origin = $check(acfKitCert('CloudFlare, Inc.', ['example.com', '*.example.com'], $year), 'strict');
    expect($origin['cert']['status'])->toBe('ok')
        ->and($origin['cert']['text'])->toContain('Cloudflare Origin CA')
        ->and($origin['cert_expiry']['status'])->toBe('ok')
        ->and($origin['cert_mode']['status'])->toBe('ok')
        ->and($origin['cert_mode']['snippet'])->toBe('aop');

    $self = $check(acfKitCert('', ['www.example.com'], $year, true), 'strict');
    expect($self['cert']['text'])->toContain('self-signed')
        ->and($self['cert_mode']['status'])->toBe('bad');

    expect($check(acfKitCert('Let\'s Encrypt', ['www.example.com'], $now + 5 * 86400), 'full')['cert_expiry']['status'])->toBe('warn')
        ->and($check(acfKitCert('Let\'s Encrypt', ['www.example.com'], $now + 5 * 86400), 'full')['cert_mode']['text'])->toContain('Full (strict)')
        ->and($check(acfKitCert('Let\'s Encrypt', ['www.example.com'], $now - 86400), 'strict')['cert_expiry']['status'])->toBe('bad')
        ->and($check(acfKitCert('Let\'s Encrypt', ['other.org'], $year), 'strict')['cert']['status'])->toBe('warn')
        ->and($check(acfKitCert('Let\'s Encrypt', ['other.org'], $year), 'strict')['cert_mode']['status'])->toBe('bad')
        ->and($check(acfKitCert('Let\'s Encrypt', ['www.example.com'], $year), 'flexible')['cert_mode']['status'])->toBe('warn')
        ->and($check(acfKitCert('Let\'s Encrypt', ['www.example.com'], $year), null)['cert_mode']['status'])->toBe('unknown');

    $none = (new CertificateCheck(static fn () => null))->check('example.com', 'strict');
    expect($none)->toHaveCount(1)->and($none[0]['status'])->toBe('unknown');

    expect(CertificateCheck::covers(acfKitCert('x', ['*.example.com'], $year), 'a.b.example.com'))->toBeFalse()
        ->and(CertificateCheck::covers(acfKitCert('x', ['*.example.com'], $year), 'example.com'))->toBeFalse()
        ->and(CertificateCheck::covers(acfKitCert('x', ['*.example.com'], $year), 'shop.example.com'))->toBeTrue();
});

it('reads the SSL mode for the certificate from the stored doctor report', function () {
    $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));
    State::put(ZoneDoctor::STATE, ['zones' => [ACF_EZ1 => ['items' => ['ssl' => ['value' => 'full']]]]]);

    expect(CertificateCheck::sslMode('example.com'))->toBe('full');
});

it('adds certificate, image and firewall findings to the network check and links the snippets', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));
    $this->app->instance(CertificateCheck::SOURCE, static fn () => acfKitCert('CloudFlare, Inc.', ['example.com'], time() + 400 * 86400));
    $ok = new \GuzzleHttp\Psr7\Response(200, ['cf-ray' => 'x'], '<html></html>');
    $redirect = new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/']);
    $check = new OriginCheck(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'example.com'], acfMockHandler([$ok, $redirect]), static fn () => true, false, static fn () => ['local' => [], 'dns' => []]);

    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['cert']['status'])->toBe('ok')
        ->and($items['cert_mode']['status'])->toBe('unknown')
        ->and($items['not_checked']['snippet'])->toBe('firewall')
        ->and($items['images:' . ACF_EZ1]['status'])->toBe('unknown')
        ->and($items->has('images_quota'))->toBeTrue()
        ->and(OriginCheck::stored()['items'])->toHaveCount(count($items));

    $doctor = Dashboard::doctor(true);
    expect($doctor['snippets'])->toHaveKey('firewall')
        ->and($doctor['snippets']['firewall'])->toContain('table inet acloudflare');
});

it('reports the cfImage quota as a problem only while images are transformed', function () {
    $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));
    $over = ['images' => 1295, 'widths' => 6, 'estimate' => 7770, 'quota' => 5000, 'percent' => 155, 'status' => 'bad', 'capped' => false];
    $quota = static fn () => collect(OriginCheck::images($over))->keyBy('key')['images_quota'];

    State::put(ZoneDoctor::STATE, ['zones' => [ACF_EZ1 => [ZoneDoctor::IMAGES_SETTING => 'off']]]);
    expect($quota()['status'])->toBe('info')
        ->and($quota()['text'])->toContain('should you use cfImage');

    config(['cms.settings.aCloudflare.images.transformations' => 'off']);
    expect($quota()['status'])->toBe('info');

    config(['cms.settings.aCloudflare.images.transformations' => 'auto']);
    State::put(ZoneDoctor::STATE, ['zones' => [ACF_EZ1 => [ZoneDoctor::IMAGES_SETTING => 'on']]]);
    expect($quota()['status'])->toBe('bad')
        ->and($quota()['text'])->toContain('155%');

    config(['cms.settings.aCloudflare.images.transformations' => 'on']);
    State::put(ZoneDoctor::STATE, ['zones' => []]);
    expect($quota()['status'])->toBe('bad');
});

it('points a real-IP finding at the nginx snippet', function () {
    $peer = EdgeRanges::load()[0];
    $ip = explode('/', $peer)[0];
    $items = collect((new OriginCheck(['REMOTE_ADDR' => $ip, 'HTTP_CF_CONNECTING_IP' => '198.51.100.7'], null, null, false))->local())->keyBy('key');

    expect($items['realip']['status'])->toBe('warn')
        ->and($items['realip']['snippet'])->toBe('nginx');
});
