<?php

namespace Tests\Unit;

use App\Enums\EtatLift;
use App\Support\MailZendesk;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les mails du Zendesk de Lift, tels qu'ils arrivent pour de bon : chaque objet
 * de ce fichier a été relevé sur la vraie boîte.
 */
class MailZendeskTest extends TestCase
{
    /** @return array<string, array{string, ?string, ?string, ?string, ?EtatLift, bool}> */
    public static function mails(): array
    {
        return [
            'accusé' => [
                'Lift Foils - We Received Your Request',
                'Your request has been received and assigned Ticket #95433.',
                '95433', null, EtatLift::Ouvert, false,
            ],
            'mise à jour' => [
                '[Lift Foils] Ticket #95433 - Nicolas Alu Mast - New Update',
                'Your support ticket has been updated with a new message',
                '95433', 'Nicolas Alu Mast', EtatLift::Repondu, false,
            ],
            'titre contenant des tirets' => [
                '[Lift Foils] Ticket #900230 - Other / General - mast - New Update', null,
                '900230', 'Other / General - mast', EtatLift::Repondu, false,
            ],
            'fermeture sous 24 h' => [
                '[Lift Foils] Wrapping up your ticket #89931 - screw inserts', null,
                '89931', 'screw inserts', EtatLift::ClotureImminente, false,
            ],
            'fermeture sous 24 h, ticket sans titre' => [
                '[Lift Foils] Wrapping up your ticket #900673', null,
                '900673', null, EtatLift::ClotureImminente, false,
            ],
            'résolu' => [
                '[Lift Foils] Ticket #95433 - Nicolas Alu Mast - Solved', null,
                '95433', 'Nicolas Alu Mast', EtatLift::Resolu, false,
            ],
            'résolu, transféré par un client italien' => [
                'R: [Lift Foils] Ticket #95433 - Nicolas Alu Mast - Solved', null,
                '95433', 'Nicolas Alu Mast', EtatLift::Resolu, false,
            ],
            'fermé' => [
                '[Lift Foils] Closing out your ticket #89931 - screw inserts', null,
                '89931', 'screw inserts', EtatLift::Ferme, false,
            ],
            'enquête : le ticket n\'est que dans le lien' => [
                '[screw inserts] Share your feedback with us',
                '<div>how we did on <a href="liftsupport.zendesk.com/hc/requests/89931">screw inserts</a></div>',
                '89931', 'screw inserts', null, true,
            ],
            'mise en copie : l\'objet est le titre' => [
                'LCS mast lock',
                'You are registered as a CC on this request (97128). Please review the message history below',
                '97128', 'LCS mast lock', EtatLift::Repondu, false,
            ],
            'tentative de création de compte' => [
                'Lift Foils sign-up attempt', 'An account already exists', null, null, null, true,
            ],
            'absence d\'un agent' => [
                'Automatic reply: Nicolas Alu Mast', 'I am out of the office', null, null, null, true,
            ],
            'réponse automatique QUI PORTE un ticket : c\'est un accusé' => [
                'Automatic reply: your request', 'assigned Ticket #90907', '90907', null, null, false,
            ],
            'agent qui écrit en direct' => [
                'RE: Lift 5 Motor cracked', 'Hello Stan, regarding ticket #95532 ...', '95532', null, null, false,
            ],
            'Sales Order de remplacement' => [
                'Lift Foils: Sales Order #SO68384', 'Please open the attached file', null, null, null, false,
            ],
        ];
    }

    #[DataProvider('mails')]
    public function test_chaque_gabarit_est_lu(string $sujet, ?string $corps, ?string $ticket, ?string $titre, ?EtatLift $etat, bool $silencieux): void
    {
        $mail = MailZendesk::lire($sujet, $corps);

        $this->assertSame($ticket, $mail->ticket, 'ticket');
        $this->assertSame($titre, $mail->titre, 'titre');
        $this->assertSame($etat, $mail->etat, 'état');
        $this->assertSame($silencieux, $mail->silencieux, 'silencieux');
    }

    public function test_hors_de_lift_seul_le_gabarit_entier_de_l_objet_designe_un_ticket(): void
    {
        $this->assertSame('900230', MailZendesk::ticketDeLObjet('RE: [Lift Foils] Ticket #900230 - Other / General - New Update'));
        $this->assertSame('90299', MailZendesk::ticketDeLObjet('RE: Lift Foils - We Received Your Request #90299'));

        // Un « #… » nu dans l'objet d'un client peut être n'importe quoi.
        $this->assertNull(MailZendesk::ticketDeLObjet('Ma commande #12345 est abîmée'));
        $this->assertNull(MailZendesk::ticketDeLObjet('Ticket #12345'));
        $this->assertNull(MailZendesk::ticketDeLObjet(null));
    }
}
