<?php

/*
 * This file is part of By Night.
 * (c) 2013-present Guillaume Sainthillier <guillaume.sainthillier@gmail.com>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

$ruleset = new TwigCsFixer\Ruleset\Ruleset();
// The fixable rules of the standard, its others (variable and argument names) off as before the rules of the Time Bundle
foreach ((new TwigCsFixer\Standard\TwigCsFixer())->getRules() as $rule) {
    if ($rule instanceof TwigCsFixer\Rules\FixableRuleInterface) {
        $ruleset->addRule($rule);
    }
}
// A date through the filter of its kind, never Twig's own nor one read from the system clock (silarhi/time-bundle)
$ruleset->addStandard(new Silarhi\TimeBundle\TwigCsFixer\TimeStandard());

$config = new TwigCsFixer\Config\Config();
$finder = new TwigCsFixer\File\Finder();
$finder->in([
    __DIR__ . '/templates',
]);
$config->setRuleset($ruleset);
// The rules of the Time Bundle lint and fix nothing
$config->allowNonFixableRules();
// It parses the templates: the tags of the bundles
$config->addTokenParser(new NotFloran\MjmlBundle\Twig\TokenParser());
$config->setCacheFile(__DIR__ . '/var/tools/.twig_cs.cache');

return $config;
