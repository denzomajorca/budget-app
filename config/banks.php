<?php

/*
| Banks the "Update my accounts" page can open. An account belongs to the first
| bank whose `match` fits its name or institution. Only public web addresses go
| here: the app never holds a sign-in and never contacts a bank itself.
*/
return [
    ['name' => 'Chase', 'match' => '/\bchase\b/i', 'url' => 'https://www.chase.com/'],
    ['name' => 'American Express', 'match' => '/\bamex\b|american express/i', 'url' => 'https://www.americanexpress.com/'],
    ['name' => 'Tropical Financial (TFCU)', 'match' => '/\btfcu\b|tropical financial/i', 'url' => 'https://www.tropicalfcu.com/login'],
    ['name' => 'John Hancock', 'match' => '/hancock/i', 'url' => 'https://myplan.johnhancock.com/us/en'],
    ['name' => 'Fidelity', 'match' => '/\bfidelity\b/i', 'url' => 'https://www.fidelity.com/'],
];
