<?php

/*
 * This file is part of ianm/twofactor.
 *
 * Copyright (c) 2023 IanM.
 *
 * For the full copyright and license information, please view the LICENSE.md
 * file that was distributed with this source code.
 */

namespace IanM\TwoFactor\Tests\integration\notification;

use Flarum\Locale\TranslatorInterface;
use Flarum\Mail\SafeSubstitution;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use IanM\TwoFactor\Event\Enabled;
use IanM\TwoFactor\Event\SecurityKeyAdded;
use IanM\TwoFactor\Event\SecurityKeyRemoved;
use IanM\TwoFactor\Notification\TwoFactorStatusChangedBlueprint;
use Illuminate\Contracts\View\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class SecurityKeyEmailTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('ianm-twofactor');

        $this->prepareDatabase([User::class => [$this->normalUser()]]);
    }

    public static function keyEvents(): array
    {
        return [
            'added' => [SecurityKeyAdded::class, 'A security key was added to your account', 'The security key "Desk key" was added'],
            'removed' => [SecurityKeyRemoved::class, 'A security key was removed from your account', 'The security key "Desk key" was removed'],
        ];
    }

    #[Test]
    #[DataProvider('keyEvents')]
    public function the_email_names_the_key(string $eventClass, string $subject, string $body)
    {
        $this->app();

        $blueprint = new TwoFactorStatusChangedBlueprint(new $eventClass(User::find(2), 'Desk key'));

        $this->assertEquals($subject, $blueprint->getEmailSubject($this->translator()));

        foreach (['plain', 'html'] as $format) {
            $rendered = html_entity_decode($this->render($blueprint, $format), ENT_QUOTES);
            $this->assertStringContainsString($body, $rendered, $format);
            $this->assertStringNotContainsString('Hello normal', $rendered, 'Core\'s layout already greets the recipient');
        }

        $this->assertEquals('Desk key', $blueprint->getData()['keyName']);
    }

    #[Test]
    public function other_changes_keep_their_wording()
    {
        $this->app();

        $blueprint = new TwoFactorStatusChangedBlueprint(new Enabled(User::find(2), true));

        $this->assertEquals('Two-Factor Authentication enabled for your account', $blueprint->getEmailSubject($this->translator()));
        $this->assertStringContainsString('Two-Factor Authentication has been enabled', $this->render($blueprint, 'plain'));
        $this->assertArrayNotHasKey('keyName', $blueprint->getData());
    }

    protected function render(TwoFactorStatusChangedBlueprint $blueprint, string $format): string
    {
        $view = $this->app()->getContainer()->make(Factory::class);
        $user = User::find(2);

        $data = [
            'blueprint' => $blueprint,
            'user' => $user,
            'unsubscribeLink' => 'http://localhost/unsubscribe',
            'settingsLink' => 'http://localhost/settings',
            'type' => $blueprint::getType(),
            'typeName' => null,
            'forumTitle' => 'Forum',
            'username' => $user->display_name,
            'userEmail' => $user->email,
            'title' => 'Notification',
        ];

        $view->share($data);

        // The mailer puts the marked translation parameters back after rendering.
        return SafeSubstitution::restore($view->make("ianm-two-factor::email.$format.status_changed", $data)->render(), $format === 'html');
    }

    protected function translator(): TranslatorInterface
    {
        return $this->app()->getContainer()->make(TranslatorInterface::class);
    }

    #[Test]
    public function the_setup_strings_are_still_translated()
    {
        foreach (['qr_tab', 'manual_tab', 'scan_qr_instruction', 'manual_entry_instruction'] as $key) {
            $this->assertNotEquals("ianm-twofactor.forum.security.$key", $this->translator()->trans("ianm-twofactor.forum.security.$key"));
        }
    }
}
