<?php

declare(strict_types=1);

namespace App\BeforeAck;

/** Declaration order determines the sequence of steps for both variants. */
enum Phase: string
{
    case Start = 'Publication';
    case Interrupt = 'Coupure contrôlée';
    case Finish = 'Relecture et second colis';

    /** Expose failed assertions to the UI and keep system exceptions in the local log. */
    public function publicMessage(\Throwable $error): string
    {
        if ($error instanceof UnconfirmedStep) {
            return $error->getMessage();
        }

        return 'Essai interrompu pendant la phase « ' . $this->value . ' ». Voir le journal du test.';
    }
}
