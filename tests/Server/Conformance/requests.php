<?php

declare(strict_types=1);

use n5s\HttpCli\Request\Request;

/**
 * The requests sent to PHP, and to a web server to record what it gives to the script. Created one at a time: some are
 * large.
 */
$get = static fn (string $target, array $headers = []): Request => new Request('GET', 'http://localhost' . $target, $headers);
$script = static fn (string $method, string $contentType, string $body, string $query = ''): Request => new Request($method, 'http://localhost/probe.php' . $query, $contentType === '' ? [] : [['Content-Type', $contentType]], $body);
$form = static fn (string $body): Request => $script('POST', 'application/x-www-form-urlencoded', $body);
$cookie = static fn (string $value): Request => $get('/probe.php', [['Cookie', $value]]);
$authorization = static fn (string $value): Request => $get('/probe.php', [['Authorization', $value]]);

$field = static fn (string $name, string $value): array => [['Content-Disposition: form-data; name="' . $name . '"'], $value];
$file = static fn (string $name, string $filename, string $contents, ?string $type = 'text/plain'): array => [
    ['Content-Disposition: form-data; name="' . $name . '"; filename="' . $filename . '"', ...($type === null ? [] : ['Content-Type: ' . $type])],
    $contents,
];
$encode = static function (array $parts, string $boundary = 'BoUnDaRy', string $lineBreak = "\r\n"): string {
    $body = '';
    foreach ($parts as [$headers, $contents]) {
        $body .= '--' . $boundary . $lineBreak . implode($lineBreak, $headers) . $lineBreak . $lineBreak . $contents . $lineBreak;
    }

    return $body . '--' . $boundary . '--' . $lineBreak;
};
$multipart = static fn (array ...$parts): Request => $script('POST', 'multipart/form-data; boundary=BoUnDaRy', $encode($parts));

$binary = static function (int $length): string {
    $data = '';
    for ($i = 0; strlen($data) < $length; $i++) {
        $data .= md5((string) $i, true);
    }

    return substr($data, 0, $length);
};

return [
    'query-simple' => static fn (): Request => $get('/probe.php?a=1&b=2'),
    'query-arrays' => static fn (): Request => $get('/probe.php?a[]=1&a[]=2&b[x][y]=3'),
    'query-duplicate' => static fn (): Request => $get('/probe.php?a=1&a=2&p=v&p=v'),
    'query-changed-names' => static fn (): Request => $get('/probe.php?a.b=1&c+d=2&e%20f=3&g[h.i]=4&%20lead=5'),
    'query-encoded-brackets' => static fn (): Request => $get('/probe.php?a%5B%5D=1&a%5B%5D=2&b%5Bk%5D=3'),
    'query-empty-parts' => static fn (): Request => $get('/probe.php?=novalue&noeq&empty=&=&&a=1'),
    'query-bytes' => static fn (): Request => $get('/probe.php?a=%E9&%E9=b&u=%C3%A9'),
    'query-plus-and-encoded' => static fn (): Request => $get('/probe.php?a=1+2&b=1%2B2&c=%26%3D&d=%25'),
    'query-unbalanced-brackets' => static fn (): Request => $get('/probe.php?a[b=1&c]=2&d[[e]]=3&f[][g]=4&h[=5'),
    'query-empty' => static fn (): Request => $get('/probe.php?'),
    'query-semicolon' => static fn (): Request => $get('/probe.php?a=1;b=2'),
    'query-nul' => static fn (): Request => $get('/probe.php?x=%00y&z%00w=1'),
    'query-over-max-input-vars' => static fn (): Request => $get('/probe.php?' . implode('&', array_map(static fn (int $i): string => "v{$i}={$i}", range(1, 1005)))),
    'query-deep-nesting' => static fn (): Request => $get('/probe.php?a' . str_repeat('[k]', 70) . '=deep&b' . str_repeat('[k]', 10) . '=ok'),
    'query-dash' => static fn (): Request => $get('/probe.php?-s'),
    'query-words' => static fn (): Request => $get('/probe.php?foo+bar'),
    'query-special-names' => static fn (): Request => $get('/probe.php?_SESSION[x]=1&GLOBALS[a]=1&_GET[x]=2&this=3'),
    'query-order' => static fn (): Request => $get('/probe.php?z=1&a=2&m=3'),
    'query-unencoded-specials' => static fn (): Request => $get('/probe.php?a=<b>&c="d"&e=\'f\'&g=h|i'),
    'query-numeric-names' => static fn (): Request => $get('/probe.php?0=a&1=b&05=c&-1=d&a[5]=x&a[]=y'),

    'path-info' => static fn (): Request => $get('/probe.php/extra/path?a=1'),
    'path-front-controller' => static fn (): Request => $get('/some/pretty/url?a=1'),
    'path-root' => static fn (): Request => $get('/'),
    'path-encoded' => static fn (): Request => $get('/a%20b/c%2Fd/%C3%A9?a=1'),
    'path-double-slash' => static fn (): Request => $get('//double//slash/?a=1'),
    'path-dot-segments' => static fn (): Request => $get('/x/../y/./z?a=1'),
    'path-extension' => static fn (): Request => $get('/feed.xml?a=1'),
    'path-info-of-the-front-controller' => static fn (): Request => $get('/index.php/foo/bar?a=1'),

    'form-simple' => static fn (): Request => $form('a=1&b=2'),
    'form-nested' => static fn (): Request => $form('a[]=1&a[]=2&u[name]=n&u[tags][]=t&u[tags][]=v'),
    'form-changed-names' => static fn (): Request => $form('a.b=1&c+d=2&e%5Bf%5D=3&g=%E9&h=1%2B1&i=x+y'),
    'form-charset' => static fn (): Request => $script('POST', 'application/x-www-form-urlencoded; charset=UTF-8', 'a=1'),
    'form-content-type-case' => static fn (): Request => $script('POST', 'Application/X-WWW-Form-URLencoded', 'a=1'),
    'form-put' => static fn (): Request => $script('PUT', 'application/x-www-form-urlencoded', 'a=1&b=2'),
    'form-patch' => static fn (): Request => $script('PATCH', 'application/x-www-form-urlencoded', 'a=1&b=2'),
    'form-delete' => static fn (): Request => $script('DELETE', 'application/x-www-form-urlencoded', 'a=1&b=2'),
    'form-without-content-type' => static fn (): Request => $script('POST', '', 'a=1&b=2'),
    'form-query-and-cookie' => static fn (): Request => $script('POST', 'application/x-www-form-urlencoded', 'a=post&p=1', '?a=get&g=1')->withAddedHeader('Cookie', 'a=cookie; c=1'),
    'form-one-megabyte' => static fn (): Request => $form('big=' . str_repeat('x', 1024 * 1024) . '&after=1'),
    'form-over-post-max-size' => static fn (): Request => $form('big=' . str_repeat('x', 9 * 1024 * 1024) . '&after=1'),
    'form-over-max-input-vars' => static fn (): Request => $form(implode('&', array_map(static fn (int $i): string => "v{$i}={$i}", range(1, 1005)))),
    'form-duplicate' => static fn (): Request => $form('a=1&a=2&a[]=3&b[]=1&b=2'),
    'form-semicolon-and-entity' => static fn (): Request => $form('a=1;b=2&amp;c=3'),
    'form-empty' => static fn (): Request => $form(''),
    'form-lowercase-header' => static fn (): Request => new Request('POST', 'http://localhost/probe.php', [['content-type', 'application/x-www-form-urlencoded']], 'a=1'),
    'form-binary' => static fn (): Request => $form("a=\xff\xfe&b=%00x&c=\x00y"),

    'multipart-fields-and-file' => static fn (): Request => $multipart($field('title', 'Hello'), $field('n', '5'), $file('doc', 'a.txt', "file content\n")),
    'multipart-arrays' => static fn (): Request => $multipart(
        $field('tags[]', 'x'),
        $field('tags[]', 'y'),
        $field('u[name]', 'n'),
        $file('f[]', '1.txt', 'one'),
        $file('f[]', '2.txt', 'two'),
        $file('docs[a][b]', '3.txt', 'three'),
    ),
    'multipart-no-type-no-name-no-contents' => static fn (): Request => $multipart($file('notype', 'n.bin', "\x00\x01\x02", null), $file('nofile', '', ''), $file('emptyfile', 'e.txt', '')),
    'multipart-odd-filenames' => static fn (): Request => $multipart(
        $file('w', 'C:\\dir\\x.txt', 'w'),
        $file('t', '../../t.txt', 't'),
        $file('q', 'a\\"b.txt', 'q'),
        $file('u', 'été.txt', 'u'),
        [['Content-Disposition: form-data; name="s"; filename*=UTF-8\'\'%C3%A9.txt', 'Content-Type: text/plain'], 's'],
        $file('d', 'dir/sub/x.txt', 'd'),
    ),
    'multipart-over-upload-max-filesize' => static fn (): Request => $multipart($file('big', 'big.bin', str_repeat('A', 3 * 1024 * 1024), 'application/octet-stream'), $field('after', '1')),
    'multipart-max-file-size-field' => static fn (): Request => $multipart($field('MAX_FILE_SIZE', '10'), $file('small', 's.txt', str_repeat('B', 100))),
    'multipart-over-max-file-uploads' => static fn (): Request => $multipart(...array_map(static fn (int $i): array => $file("f{$i}", "{$i}.txt", "c{$i}"), range(1, 22))),
    'multipart-changed-and-duplicate-names' => static fn (): Request => $multipart($field('a.b', '1'), $field('c d', '2'), $field('dup', '1'), $field('dup', '2'), $file('x.y', 'f.txt', 'f')),
    'multipart-quoted-boundary' => static fn (): Request => $script('POST', 'multipart/form-data; boundary="q b\'()+_,-./:=?"', $encode([$field('a', '1'), $file('f', 'f.txt', 'f')], 'q b\'()+_,-./:=?')),
    'multipart-charset-before-boundary' => static fn (): Request => $script('POST', 'Multipart/Form-Data; charset=utf-8; boundary=BoUnDaRy', $encode([$field('a', '1')])),
    'multipart-line-feeds' => static fn (): Request => $script('POST', 'multipart/form-data; boundary=BoUnDaRy', $encode([$field('a', '1'), $file('f', 'f.txt', 'f')], lineBreak: "\n")),
    'multipart-preamble-and-epilogue' => static fn (): Request => $script('POST', 'multipart/form-data; boundary=BoUnDaRy', "preamble text\r\n" . $encode([$field('a', '1')]) . "epilogue text\r\n"),
    'multipart-put' => static fn (): Request => $script('PUT', 'multipart/form-data; boundary=BoUnDaRy', $encode([$field('a', '1'), $file('f', 'f.txt', 'f')])),
    'multipart-mixed' => static fn (): Request => $script('POST', 'multipart/mixed; boundary=BoUnDaRy', $encode([$field('a', '1')])),
    'multipart-without-its-end' => static fn (): Request => $script('POST', 'multipart/form-data; boundary=BoUnDaRy', substr($encode([$field('a', '1'), $file('f', 'f.txt', 'f')]), 0, -strlen("--BoUnDaRy--\r\n"))),
    'multipart-without-boundary' => static fn (): Request => $script('POST', 'multipart/form-data', $encode([$field('a', '1')])),
    'multipart-boundary-inside' => static fn (): Request => $multipart($file('bin', 'b.bin', "\x00\xff--BoUnDaRyx\r\n--BoUnDaR\r\nrest", 'application/octet-stream')),
    'multipart-field-and-file-of-one-name' => static fn (): Request => $multipart($field('same', 'field'), $file('same', 's.txt', 'file')),
    'multipart-other-part-headers' => static fn (): Request => $multipart(
        [['Content-Disposition: form-data; name="h"; filename="h.txt"', 'Content-Type: text/x-custom; charset=utf-8', 'X-Extra: 1', 'Content-Transfer-Encoding: binary'], 'h'],
        [['content-disposition: FORM-DATA; NAME="lower"'], 'l'],
        [['Content-Disposition: form-data; name=unquoted'], 'u'],
    ),
    'multipart-mixed-keys' => static fn (): Request => $multipart($file('f[a]', 'a.txt', 'a'), $file('f[b][]', 'b.txt', 'b'), $file('f[]', 'c.txt', 'c'), $field('f[x]', 'field')),

    'body-empty-object' => static fn (): Request => $script('POST', 'application/json', '{}'),
    'body-nested-empty-object' => static fn (): Request => $script('POST', 'application/json', '{"o":{}}'),
    'body-floats-and-spaces' => static fn (): Request => $script('POST', 'application/json', "{ \"a\" : 1.0,\n \"b\":1e3 , \"u\":\"\\u00e9\" }\n"),
    'body-invalid-json' => static fn (): Request => $script('POST', 'application/json', '{bad json'),
    'body-text' => static fn (): Request => $script('POST', 'text/plain', "line1\nline2\n"),
    'body-all-bytes' => static fn (): Request => $script('POST', 'application/octet-stream', implode('', array_map(chr(...), range(0, 255)))),
    'body-zero' => static fn (): Request => $script('POST', 'text/plain', '0'),
    'body-empty' => static fn (): Request => $script('POST', 'application/json', ''),
    'body-of-a-get' => static fn (): Request => $script('GET', 'application/json', '{"q":1}'),
    'body-of-a-delete' => static fn (): Request => $script('DELETE', 'application/json', '{"id":1}'),
    'body-without-content-type' => static fn (): Request => $script('POST', '', '{"a":1}'),
    'body-json-declared-as-form' => static fn (): Request => $form('{"a":1}'),
    'body-xml' => static fn (): Request => $script('POST', 'text/xml; charset=utf-8', '<?xml version="1.0"?><a>1</a>'),
    'body-json-with-charset' => static fn (): Request => $script('PUT', 'application/json; charset=utf-8', '{"a":[]}'),
    'body-compressed' => static fn (): Request => $script('POST', 'application/json', (string) hex2bin('1f8b0800000000000013ab564a54b232ac0500afac1b5607000000'))->withAddedHeader('Content-Encoding', 'gzip'),

    'cookie-simple' => static fn (): Request => $cookie('a=1; b=2'),
    'cookie-duplicate' => static fn (): Request => $cookie('a=1; a=2; b=x'),
    'cookie-two-headers' => static fn (): Request => $cookie('a=1')->withAddedHeader('Cookie', 'b=2'),
    'cookie-encoded-values' => static fn (): Request => $cookie('a=%20b%2B; c=d+e; f=%E9; g=%C3%A9'),
    'cookie-odd-names' => static fn (): Request => $cookie('a.b=1; c[d]=2; e f=3;  lead=4; $Version=1; flag; =x; q="quoted value"; k[]=1; k[]=2'),
    'cookie-commas' => static fn (): Request => $cookie('a=1, b=2; c=3,d=4'),
    'cookie-prefixes-and-session' => static fn (): Request => $cookie('__Host-x=1; PHPSESSID=abc123; __Secure-y=2'),
    'cookie-no-space-and-equal-signs' => static fn (): Request => $cookie('a=1;b=2;c=x=y=z;d='),
    'cookie-form-and-query' => static fn (): Request => $script('POST', 'application/x-www-form-urlencoded', 'k=post', '?k=get')->withAddedHeader('Cookie', 'k=cookie; only=c'),
    'cookie-lowercase-header' => static fn (): Request => $get('/probe.php', [['cookie', 'a=1']]),

    'authorization-basic' => static fn (): Request => $authorization('Basic ' . base64_encode('user:pass')),
    'authorization-colon-in-password' => static fn (): Request => $authorization('Basic ' . base64_encode('user:pa:ss:')),
    'authorization-empty-password' => static fn (): Request => $authorization('Basic ' . base64_encode('user:')),
    'authorization-no-colon' => static fn (): Request => $authorization('Basic ' . base64_encode('useronly')),
    'authorization-utf8' => static fn (): Request => $authorization('Basic ' . base64_encode('usér:pàss')),
    'authorization-lowercase-scheme' => static fn (): Request => $authorization('basic ' . base64_encode('user:pass')),
    'authorization-bearer' => static fn (): Request => $authorization('Bearer abc.def.ghi'),
    'authorization-digest' => static fn (): Request => $authorization('Digest username="u", realm="r", nonce="n", uri="/probe.php", response="x"'),
    'authorization-invalid-base64' => static fn (): Request => $authorization('Basic !!!notbase64!!!'),
    'authorization-proxy' => static fn (): Request => $get('/probe.php', [['Proxy-Authorization', 'Basic ' . base64_encode('p:q')]]),
    'authorization-spaces' => static fn (): Request => $authorization('Basic   ' . base64_encode('user:pass')),
    'authorization-lowercase-header' => static fn (): Request => $get('/probe.php', [['authorization', 'Basic ' . base64_encode('user:pass')]]),

    'header-repeated' => static fn (): Request => $get('/probe.php', [['X-Multi', 'a'], ['X-Multi', 'b'], ['Accept', 'text/html'], ['Accept', 'application/json']]),
    'header-case' => static fn (): Request => new Request('POST', 'http://localhost/probe.php', [['content-type', 'application/json'], ['USER-AGENT', 'ua/1'], ['aCcEpT-LaNgUaGe', 'fr']], '{"a":1}'),
    'header-odd-names' => static fn (): Request => $get('/probe.php', [['X_Under_Score', '1'], ['X.Dot', '2'], ['X-Dash-More', '3'], ['123', '4'], ['X-Under_Mix', '5']]),
    'header-none' => static fn (): Request => $get('/probe.php'),
    'header-content-md5' => static fn (): Request => $script('POST', 'text/plain', 'abc')->withAddedHeader('Content-MD5', 'Q2hlY2sgSW50ZWdyaXR5IQ=='),
    'header-seven-kilobytes' => static fn (): Request => $get('/probe.php', [['X-Long', str_repeat('v', 7000)]]),
    'header-empty-and-spaces' => static fn (): Request => $get('/probe.php', [['X-Empty', ''], ['X-Spaces', '   padded   '], ['X-Tab', "a\tb"]]),
    'header-not-ascii' => static fn (): Request => $get('/probe.php', [['X-Latin', "caf\xe9"], ['X-Utf8', 'café']]),
    'header-other-host-and-port' => static fn (): Request => $get('/probe.php', [['Host', 'example.com:8080']]),
    'header-other-host' => static fn (): Request => $get('/probe.php', [['Host', 'example.com']]),
    'header-forwarded' => static fn (): Request => $get('/probe.php', [['X-Forwarded-Proto', 'https'], ['X-Forwarded-For', '203.0.113.7'], ['X-Forwarded-Host', 'public.example']]),
    'header-content-type-of-a-get' => static fn (): Request => $get('/probe.php', [['Content-Type', 'text/plain']]),
    'header-proxy' => static fn (): Request => $get('/probe.php', [['Proxy', 'http://proxy.example:3128']]),
    'header-nothing-added' => static fn (): Request => $script('POST', 'text/plain', 'x'),
    'header-sixty-four-kilobytes' => static fn (): Request => $get('/probe.php', [['X-Huge', str_repeat('h', 64 * 1024)]]),
    'header-ninety' => static fn (): Request => $get('/probe.php', array_map(static fn (int $i): array => ["X-H{$i}", "v{$i}"], range(1, 90))),

    'method-head' => static fn (): Request => $script('HEAD', '', '', '?a=1'),
    'method-options' => static fn (): Request => $script('OPTIONS', '', '', '?a=1'),
    'method-purge' => static fn (): Request => $script('PURGE', '', '', '?a=1'),
    'method-propfind' => static fn (): Request => $script('PROPFIND', '', '', '?a=1'),
    'method-trace' => static fn (): Request => $script('TRACE', '', '', '?a=1'),
    'method-link' => static fn (): Request => $script('LINK', '', '', '?a=1'),
    'method-put' => static fn (): Request => $script('PUT', 'application/json', '{"a":1}', '?a=1'),
    'method-patch' => static fn (): Request => $script('PATCH', 'application/json', '{"a":1}', '?a=1'),
    'method-options-with-a-body' => static fn (): Request => $script('OPTIONS', 'application/json', '{"a":1}'),
    'method-post-to-the-front-controller' => static fn (): Request => new Request('POST', 'http://localhost/api/items?a=1', [['Content-Type', 'application/json']], '{"a":1}'),

    'large-json' => static fn (): Request => $script('POST', 'application/json', '{"d":"' . str_repeat('j', 1024 * 1024) . '"}'),
    'large-binary-put' => static fn (): Request => $script('PUT', 'application/octet-stream', str_repeat("\x00\x01\x02\x03", 4 * 1024 * 1024)),
    'large-binary-post' => static fn (): Request => $script('POST', 'application/octet-stream', str_repeat("\x00\x01\x02\x03", 4 * 1024 * 1024)),
    'large-upload' => static fn (): Request => $multipart($field('a', '1'), $file('f', 'm.bin', $binary(1024 * 1024), 'application/octet-stream')),
];
