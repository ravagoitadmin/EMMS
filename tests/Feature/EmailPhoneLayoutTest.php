<?php

namespace Tests\Feature;

use App\Mail\EmmsAccessGrantedMail;
use App\Mail\MaintenanceDueMail;
use App\Models\AppUser;
use App\Models\Equipment;
use Tests\TestCase;

/**
 * The emails other than work orders follow the same idea as the work order ones: the card fills a phone with only a
 * thin side margin, label above value, a full-width button, and no greeting.
 */
class EmailPhoneLayoutTest extends TestCase
{
    /**
     * @return array<string, string>
     */
    private function renderedEmails(): array
    {
        $user = new AppUser(['user_fname' => 'Mia', 'user_email' => 'mia@example.test']);
        $equipment = (new Equipment)->forceFill(['eqm_id' => 1, 'eqm_name' => 'Forklift 3', 'eqm_prc_code' => 'FK-3']);

        return [
            'time out' => view('emails.asset-movement', [
                'kind' => 'out', 'assetType' => 'Equipment', 'assetLabel' => 'FK-3', 'details' => ['Yard' => 'Valenzuela'],
                'note' => null, 'tripUrl' => 'https://ems.test/trips/1', 'profileUrl' => null,
            ])->render(),
            'rfid alert' => view('emails.rfid.alert', [
                'kind' => 'down', 'headline' => 'Scanner offline', 'explanation' => 'No scans for an hour.', 'details' => ['Reader' => 'Gate 1'], 'steps' => ['Check the power'],
            ])->render(),
            'inspection or arrival report' => view('emails.partials.details-card', [
                'title' => 'Equipment arrival report', 'intro' => 'A unit came back.', 'rows' => ['Unit' => 'FK-3'], 'url' => 'https://ems.test/r/1', 'button' => 'Open the report', 'footer' => 'Sent by EMS.',
            ])->render(),
            'access granted' => (new EmmsAccessGrantedMail($user))->render(),
            'maintenance due' => (new MaintenanceDueMail($equipment))->render(),
        ];
    }

    public function test_every_other_email_has_thin_side_margins_on_a_phone_and_no_greeting(): void
    {
        foreach ($this->renderedEmails() as $name => $html) {
            $this->assertStringContainsString('padding-left: 8px !important', $html, "{$name} has thin side margins on a phone");
            $this->assertStringContainsString('background-color:#f4f4f5;padding:8px 0;', $html, "{$name} has no wide gray frame");
            $this->assertStringNotContainsString('padding:40px 0', $html, $name);
            $this->assertDoesNotMatchRegularExpression('/>\s*(Hello|Hi|Dear)\b/i', $html, "{$name} goes straight to the point, with no greeting");
        }
    }

    public function test_the_card_is_not_a_fixed_600_pixels_wide(): void
    {
        foreach ($this->renderedEmails() as $name => $html) {
            $this->assertStringContainsString('max-width:600px', $html, $name);
            $this->assertStringNotContainsString('width="600"', $html, $name);
        }
    }
}
