<?php

use App\Services\FullText\SiteConfigParser;

test('directives, replacements and headers are parsed and comments ignored', function () {
    $config = (new SiteConfigParser)->parse(<<<'TXT'
        # a comment
        body: //article[@id='main']
        body: //div[@class="content"]
        strip: //nav
        strip_id_or_class: 'sidebar'
        strip_image_src: doubleclick.net
        replace_string(<a-img): <img
        find_string: <amp-img
        replace_string: <img
        http_header(User-Agent): Mozilla/5.0
        next_page_link: //a[@rel='next']
        autodetect_on_failure: no
        login_uri: https://example.com/login
        TXT);

    expect($config->body)->toBe(["//article[@id='main']", '//div[@class="content"]'])
        ->and($config->strip)->toBe(['//nav'])
        ->and($config->stripIdOrClass)->toBe(['sidebar'])
        ->and($config->stripImageSrc)->toBe(['doubleclick.net'])
        ->and($config->replacements)->toBe([['<a-img', '<img'], ['<amp-img', '<img']])
        ->and($config->httpHeaders)->toBe(['User-Agent' => 'Mozilla/5.0'])
        ->and($config->nextPageLink)->toBe(["//a[@rel='next']"])
        ->and($config->autodetectOnFailure)->toBeFalse();
});
