<?php
/**
 * Migratie 2.7.1: formulieren opnieuw genereren. Vervallen: 2.7.2 exporteert alle formulieren, ook de subformulieren.
 *
 * Deze migratie laadde het script van 2.7.2. Omdat 2.7.2 daarna zelf ook draait, in hetzelfde proces, werden de functies in dat script
 * twee keer gedeclareerd, en dat breekt PHP af. Overschrijven doet de export nooit, dus een tweede keer voegde niets toe.
 */

echo "Overgeslagen: 2.7.2 exporteert de formulieren.\n";
return true;
