<?php

declare(strict_types=1);

/*
 * French texts of the ISPmanager plugin's own code, on top of the shared core's locales/fr.php (the build merges both).
 * tools/i18n.py checks that this file covers exactly the texts the core does not have.
 */
return [
    'ISPmanager could not add the DNS record.' => 'ISPmanager n\'a pas pu ajouter l\'enregistrement DNS.',
    'ISPmanager could not be reached on this server.' => 'ISPmanager est injoignable sur ce serveur.',
    'ISPmanager did not make the change. Its licence may not be active: please ask your hosting provider.' => 'ISPmanager n\'a pas effectué la modification. Sa licence n\'est peut-être pas active : contactez votre hébergeur.',
    'ISPmanager refused the request without a reason.' => 'ISPmanager a refusé la demande sans en donner la raison.',
    'ISPmanager refused the request: {reason}.' => 'ISPmanager a refusé la demande : {reason}.',
    'The folder for private keys could not be created in your home directory.' => 'Le dossier des clés privées n\'a pas pu être créé dans votre répertoire personnel.',
    'The private key could not be created.' => 'La clé privée n\'a pas pu être créée.',
    'The private key could not be saved (is the disk full?).' => 'La clé privée n\'a pas pu être enregistrée (le disque est-il plein ?).',
    'The private key is no longer on this server.' => 'La clé privée n\'est plus sur ce serveur.',
    'under SSL certificates, added together with its certificate (ISPmanager takes no key on its own)' => 'dans Certificats SSL, ajoutée avec son certificat (ISPmanager n\'accepte pas de clé seule)',
    '{domain} is not one of your websites in ISPmanager.' => '{domain} n\'est pas l\'un de vos sites dans ISPmanager.',
];
