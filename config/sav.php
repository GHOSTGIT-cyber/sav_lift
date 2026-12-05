<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Compte administrateur
    |--------------------------------------------------------------------------
    |
    | Utilisé par Database\Seeders\AdminUserSeeder pour créer — ou remettre à
    | jour — le compte qui ouvre le panneau /admin.
    |
    | On passe par la config plutôt que d'appeler env() dans le seeder : une
    | fois `php artisan config:cache` exécuté (ce que fait le conteneur au
    | démarrage), env() ne lit plus le .env et renverrait toujours les valeurs
    | par défaut.
    |
    */

    'admin' => [
        'nom' => env('ADMIN_NAME', 'Admin SAV'),
        'email' => env('ADMIN_EMAIL', 'admin@liftfoils.fr'),
        'password' => env('ADMIN_PASSWORD', 'password'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Boîte SAV
    |--------------------------------------------------------------------------
    |
    | L'adresse relevée par `sav:fetch-mail`. Elle sert aussi de garde-fou : un
    | message dont l'expéditeur est cette adresse est ignoré, sans quoi l'accusé
    | de réception finirait par se répondre à lui-même.
    |
    | Par défaut, c'est l'identifiant IMAP — c'est le cas chez OVH. Mais un
    | identifiant n'est pas toujours une adresse (alias de connexion, Exchange
    | en `DOMAINE\utilisateur`…) : `SAV_MAILBOX` permet alors de les dissocier.
    | Si les deux divergent sans qu'on le dise, le garde-fou anti-boucle ne
    | reconnaît plus la boîte et l'outil peut se répondre à lui-même.
    |
    */

    'mailbox' => env('SAV_MAILBOX', env('IMAP_USERNAME', 'sav@liftfoils.fr')),

    /*
    |--------------------------------------------------------------------------
    | Interrupteur général d'envoi (Bloc 3-B)
    |--------------------------------------------------------------------------
    |
    | Cran de sûreté au-dessus de tout envoi sortant (accusé de réception,
    | demande d'infos, brouillon Lift). À `false`, RIEN ne part : l'envoi est
    | simulé et journalisé. Contrôlé en un seul point (App\Services\Mail\Expediteur).
    |
    | Par défaut `false` : on n'envoie jamais tant que ce n'est pas activé
    | explicitement, feu vert humain donné.
    |
    | Lu par filter_var et non par un cast (bool) : `(bool) "false"` vaut TRUE en
    | PHP. Or une valeur peut arriver entre guillemets (variable « Literal » de
    | Coolify, copier-coller d'un .env) : le cast aurait alors ouvert les envois.
    | Ici, seule une valeur clairement vraie (true, 1, yes, on) active l'envoi ;
    | tout le reste — faute de frappe comprise — le laisse fermé.
    |
    */

    'envoi_actif' => filter_var(env('SAV_ENVOI_ACTIF', false), FILTER_VALIDATE_BOOL),

    'imap' => [

        'dossier' => env('SAV_IMAP_FOLDER', 'INBOX'),

        // Fenêtre de relève, en jours. La déduplication se fait sur le
        // Message-ID et non sur le flag \Seen : des humains lisent la même
        // boîte et marquent les mails comme lus. On repasse donc volontairement
        // sur des messages déjà traités, et cette fenêtre borne ce recouvrement.
        'jours' => (int) env('SAV_FETCH_DAYS', 14),

    ],

    /*
    |--------------------------------------------------------------------------
    | Pièces jointes
    |--------------------------------------------------------------------------
    |
    | Les clients envoient des vidéos du défaut. Au-delà de cette taille, la
    | pièce est ignorée — et journalisée — plutôt qu'écrite sur le disque.
    |
    */

    'max_attachment_mb' => (int) env('SAV_MAX_ATTACHMENT_MB', 40),

    /*
    |--------------------------------------------------------------------------
    | Taille maximale d'un message relevé
    |--------------------------------------------------------------------------
    |
    | Le vrai garde-fou contre l'OOM. La librairie IMAP décode le corps entier
    | — pièces jointes comprises — en mémoire dès qu'on le parse : filtrer les
    | pièces jointes après coup n'y change rien. On interroge donc d'abord la
    | taille RFC822 annoncée par le serveur, et on laisse le message dans la
    | boîte (non lu, journalisé) s'il dépasse cette limite.
    |
    | À garder sous le `memory_limit` de PHP, avec une marge : le message est
    | chargé encodé (base64, +33 %) puis décodé.
    |
    */

    'max_message_mb' => (int) env('SAV_MAX_MESSAGE_MB', 60),

    /*
    |--------------------------------------------------------------------------
    | Rattachement d'un mail à un dossier existant
    |--------------------------------------------------------------------------
    |
    | Le threading (In-Reply-To / References) suffit quand le client répond à un
    | mail. Il ne suffit pas quand un téléphone envoie trois photos à la suite :
    | ces messages-là n'ont ni fil ni objet, et chacun ouvrait jusqu'ici son
    | propre dossier. Les pièces d'un même cas — étiquette, facture, photos,
    | vidéo — finissaient éparpillées sur cinq dossiers, dont aucun n'était
    | complet.
    |
    | D'où deux replis, bornés dans le temps et TOUJOURS restreints au même
    | expéditeur (deux clients qui écrivent « Problème batterie » ne parlent pas
    | du même dossier) :
    |
    |   - `sujet_jours`   : deux messages dont l'objet se réduit au même noyau
    |                       (voir App\Support\SujetMail) parlent du même dossier.
    |   - `rafale_heures` : un message SANS objet est la suite de la
    |                       conversation en cours — la photo qu'on avait oubliée.
    |                       Fenêtre volontairement courte : c'est le repli le
    |                       plus faible, celui qui pourrait fusionner deux
    |                       demandes distinctes du même client.
    |
    | Un dossier clos n'est jamais rouvert par ces replis.
    |
    */

    'rattachement' => [
        'sujet_jours' => (int) env('SAV_RATTACH_SUJET_JOURS', 30),
        'rafale_heures' => (int) env('SAV_RATTACH_RAFALE_HEURES', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Expéditeurs à qui l'on n'accuse jamais réception
    |--------------------------------------------------------------------------
    |
    | Lift et son Zendesk nous écrivent : leurs mails alimentent bien un
    | dossier, mais leur envoyer un accusé destiné à un client n'aurait aucun
    | sens — et risquerait d'ouvrir un ticket chez eux.
    |
    | Comparé en sous-chaîne sur l'adresse de l'expéditeur, en minuscules.
    |
    */

    'expediteurs_partenaires' => [
        'liftfoils.com',
        'zendesk.com',
        'zendesk.fr',
    ],

    /*
    |--------------------------------------------------------------------------
    | Expéditeurs de la maison
    |--------------------------------------------------------------------------
    |
    | L'équipe écrit à sav@ en permanence : depuis les boîtes de la société,
    | depuis les mails perso avec sav@ en copie, pour se transmettre une
    | étiquette d'expédition ou transférer un ticket Lift.
    |
    | Ces gens-là ne sont jamais des clients. Sans cette liste, chacun de leurs
    | mails ouvre un dossier dont le « client » est un collègue, à qui l'outil
    | réclame ensuite une facture et des photos.
    |
    | Adresse complète ou domaine entier ; comparé en sous-chaîne, en minuscules.
    | Séparé par des virgules dans SAV_EXPEDITEURS_INTERNES.
    |
    */

    'expediteurs_internes' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SAV_EXPEDITEURS_INTERNES', implode(',', [
            'efoilcotedazur.com',
            'efoilcotedazur.fr',
            'efoil-france.com',
            'liftfoils.fr',
            'slkingenierie.com',
            'legrand.florian.pro@gmail.com',
            'annakoziello@gmail.com',
        ]))),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Extraction IA (Bloc 2)
    |--------------------------------------------------------------------------
    |
    | La couche IA lit un mail SAV et en extrait produit / modèle / MHS / Sales
    | Order / contexte / urgence, en **verbatim ou null** — jamais inventé.
    | Isolée derrière App\Services\Ia\MailExtractor (point de bascule fournisseur).
    |
    | Fournisseur, au choix (SAV_IA_FOURNISSEUR) :
    |   - **claude** : Claude d'Anthropic (API Messages, SDK officiel) ;
    |   - **openai** (défaut) : n'importe quelle API **compatible OpenAI**
    |     (chat/completions). Par défaut OpenRouter (modèles gratuits) ; pour xAI
    |     Grok en direct, SAV_IA_URL=https://api.x.ai/v1/chat/completions et
    |     SAV_IA_MODELE=grok-….
    |
    | La clé n'est lue QUE via cette config, jamais en dur dans le code. Sans clé,
    | l'extraction est désactivée : la relève crée les dossiers sans les enrichir.
    |
    */

    'ia' => [

        // Quel protocole parle App\Services\Ia\ClientIa :
        //   'claude' : Claude (Anthropic), via le SDK officiel — clé ANTHROPIC_API_KEY,
        //              réglages dans la section `claude` ci-dessous ;
        //   'openai' : tout fournisseur compatible OpenAI (OpenRouter, Groq, xAI) —
        //              clé SAV_IA_CLE, réglages `url` / `modele` / `json_mode`.
        'fournisseur' => env('SAV_IA_FOURNISSEUR', 'openai'),

        // La clé du fournisseur ACTIF. C'est elle, et elle seule, qui décide si
        // l'IA est branchée (ClientIa::estConfigure, ServiceExtraction).
        'cle' => env('SAV_IA_FOURNISSEUR', 'openai') === 'claude'
            ? env('ANTHROPIC_API_KEY')
            : env('SAV_IA_CLE', env('OPENROUTER_API_KEY', env('GROQ_API_KEY'))),

        // --- Claude (SAV_IA_FOURNISSEUR=claude) -------------------------------
        'claude' => [

            // Le modèle Claude le plus capable du moment. Au volume du SAV (quelques
            // dizaines de dossiers par mois, trois appels chacun), la facture reste
            // de l'ordre de quelques euros par mois. Moins cher, au prix d'un peu de
            // finesse sur le tri : claude-sonnet-5-5, ou claude-haiku-5-5.
            'modele' => env('SAV_CLAUDE_MODELE', 'claude-opus-5-5'),

            // Profondeur de réflexion : low | medium | high | xhigh | max.
            // `medium` suffit pour extraire, trier et rédiger un mail court ;
            // `low` répond plus vite, `high` est plus soigneux.
            'effort' => env('SAV_CLAUDE_EFFORT', 'medium'),

            // Plafond PAR réponse, raisonnement compris (Claude réfléchit avant de
            // répondre). On paie les tokens produits, pas le plafond.
            'max_tokens' => (int) env('SAV_CLAUDE_MAX_TOKENS', 16000),

            // Secondes. Le brouillon Lift est généré sur clic dans le panneau : à
            // garder sous le max_execution_time de PHP.
            'timeout' => (int) env('SAV_CLAUDE_TIMEOUT', 90),

            // Nouvelles tentatives du SDK sur panne réseau, 5xx ou 429 passager.
            'tentatives' => (int) env('SAV_CLAUDE_TENTATIVES', 2),
        ],

        // --- Compatible OpenAI (SAV_IA_FOURNISSEUR=openai) --------------------

        // Tout fournisseur parlant « chat/completions » convient. Repli tout prêt
        // si le gratuit d'OpenRouter se tarit — Groq, gratuit et généreux :
        //   SAV_IA_URL=https://api.groq.com/openai/v1/chat/completions
        //   SAV_IA_MODELE=llama-3.3-70b-versatile
        // Basculer = changer ces deux variables d'env + la clé. Zéro code.
        'url' => env('SAV_IA_URL', 'https://openrouter.ai/api/v1/chat/completions'),

        // Modèle **gratuit** (0 $ en entrée comme en sortie), comparé sur un vrai
        // mail SAV français : Gemma est le seul à tout extraire juste (catégorie
        // produit ET modèle ET MHS verbatim). Les autres confondent produit et
        // modèle — ce qui n'est plus anodin depuis que l'accusé de réception
        // réclame au client ce que l'extraction n'a pas trouvé.
        //
        // Écartés, mesurés : qwen3-next (429, saturé chez le fournisseur),
        // gpt-oss-20b et nemotron-nano (produit = « Lift4 »), nemotron-3-super
        // (sort du charabia). ⚠️ Les « :free » vont et viennent : en cas de 404
        // ou de 429 persistant, relister via https://openrouter.ai/api/v1/models.
        'modele' => env('SAV_IA_MODELE', 'google/gemma-4-26b-a4b-it:free'),

        'timeout' => (int) env('SAV_IA_TIMEOUT', 30),

        'max_tokens' => (int) env('SAV_IA_MAX_TOKENS', 1024),

        // Force une sortie JSON valide côté fournisseur (response_format). Débrayable
        // si un modèle gratuit ne le supporte pas : le prompt demande déjà du JSON
        // et le parsing est tolérant (fences Markdown, prose autour).
        'json_mode' => filter_var(env('SAV_IA_JSON_MODE', true), FILTER_VALIDATE_BOOL),

        // Attribution facultative envoyée à OpenRouter (en-têtes Referer/Title).
        'app_url' => env('SAV_IA_APP_URL', env('APP_URL', 'https://sav.efoilcotedazur.fr')),
        'app_titre' => env('SAV_IA_APP_TITRE', 'SAV Lift Foils'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Lift Foils (Bloc 3-C)
    |--------------------------------------------------------------------------
    |
    | Destinataire des brouillons SAV et vocabulaire maison, injecté dans le
    | prompt du rédacteur. Les « Issue Types » Zendesk de Lift sont configurables
    | (liste séparée par des virgules) — laissés vides tant que Lift ne les fournit
    | pas ; le brouillon décrit alors le problème librement.
    |
    */

    'lift' => [
        'email' => env('SAV_LIFT_EMAIL', 'help@liftfoils.com'),
        'issue_types' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('SAV_LIFT_ISSUE_TYPES', '')),
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Portail Zendesk de Lift (Bloc 3-D — repli)
    |--------------------------------------------------------------------------
    |
    | La sync auto des statuts a été testée (Bloc 3-D) : l'auth mot de passe sur
    | l'API requester est fermée côté Lift (401). On reste donc en repli : les
    | mails de notification Zendesk se rattachent aux dossiers (Bloc 1), le n° de
    | ticket est saisi à la main, et on offre un lien profond vers le portail.
    |
    */

    'zendesk' => [
        'portail_url' => env('SAV_ZENDESK_PORTAIL', 'https://liftsupport.zendesk.com'),
        // Passera à true le jour où Lift fournit un token API (sync en lecture seule).
        'sync_active' => filter_var(env('SAV_ZENDESK_SYNC', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mode démonstration (Bloc 4-bis)
    |--------------------------------------------------------------------------
    |
    | Une instance publique, SANS MOT DE PASSE, peuplée de dossiers fictifs, pour
    | montrer l'outil sans donner d'accès à la production.
    |
    | ⚠️ Ce drapeau ne suffit pas à lui seul, et c'est délibéré : App\Support\ModeDemo
    | exige EN PLUS que l'instance soit incapable de toucher au monde réel (aucun
    | mot de passe IMAP, aucun envoi possible). Sans quoi le mode démo se refuse.
    | Le même code tourne en prod : une faute de frappe dans les variables d'env ne
    | doit jamais y ouvrir le panneau à tout Internet.
    |
    | Ne JAMAIS mettre SAV_DEMO=true sur l'app de production.
    |
    */

    'demo' => [

        'actif' => filter_var(env('SAV_DEMO', false), FILTER_VALIDATE_BOOL),

        // Le compte sous lequel le visiteur est connecté d'office. Créé par
        // Database\Seeders\DemoSeeder ; sans mot de passe utilisable.
        'email' => env('SAV_DEMO_EMAIL', 'demo@liftfoils.fr'),
    ],

];
