# Ace Electric Billing

Le dossier `billing/` se déploie à côté de Joomla dans `public_html` par le gestionnaire de fichiers DirectAdmin ou cPanel. Le portail utilise PHP 8.1 ou ultérieur, cURL, les sessions PHP et HTTPS. Son interface est en anglais comme le site. En l’absence de configuration, la page publique dirige les employés vers QuickBooks Online. Le client accède à sa facture via le lien personnel envoyé par QuickBooks.

Le fichier `templates/webaction_ace/sppagebuilder/addons/aceheader/site.php` se déploie au même emplacement dans Joomla. Pour un visiteur, le bouton **Client Zone** affiche **Espace client** en français et ouvre le lien configuré dans le module **Ace Electric — Site Header**. Après connexion à Joomla, il mène à `/billing/` et affiche **Billing** ou **Facturation**. Le script `billing/header-language.js` met le bouton à jour quand la langue change dans GPTranslate. Le module utilise le réglage **Pas de cache**. L’accès employé aux données comptables conserve sa propre authentification Intuit.

Le modèle `templates/webaction_ace/html/mod_login/default.php` localise aussi le formulaire de connexion **Client Zone** (module 115). Les libellés anglais et français de ce modèle sont utilisés au chargement de la page et lors des changements de langue.

Les employés peuvent rechercher un article par code ou description, saisir les quantités au clavier et convertir directement les pieds ou les mètres sur la ligne. Une soumission permet de calculer un prix unitaire à partir du coût, des frais généraux et de la marge brute. Les taux de taxe viennent du catalogue QuickBooks ou d’un choix explicite sur la ligne. L’historique donne accès aux PDF officiels. **Jobs in progress** conserve le client, la description et les lignes de matériel ou de services dans le stockage privé de la société. Un chantier enregistré peut ensuite produire une facture. **Purchase orders** affiche les bons de commande et permet à l’administrateur de comparer les prix avant de modifier les champs choisis du catalogue.

L’administrateur peut installer la table privée `legacy-items.json` dans **Billing access**. Le fichier associe chaque numéro Trade-Master au nom complet unique d’un article QuickBooks. Le portail vérifie le catalogue actif et lie le résultat à la société de production. Conserver les exports, les correspondances et les dossiers de chantiers hors du dépôt et de la racine Web.

Déployer également `templates/webaction_ace/html/com_users/profile/billing.php` dans le modèle Joomla actif. **My invoices** utilise la session du site. Dans **Billing access**, l’administrateur associe le numéro d’utilisateur Joomla affiché au client à sa fiche QuickBooks et confirme son courriel de facturation. La consultation vérifie ces deux identités et l’appartenance de chaque facture envoyée. Le lien de paiement provient d’Intuit quand celui-ci le fournit. Le même écran permet d’accorder et de retirer les accès employés supplémentaires.

## Raccordement à QuickBooks Online Canada

1. Préparer une application Intuit et une société de test. Enregistrer exactement l’URL de rappel indiquée dans `config.example.php`. Utiliser les clés et le realm de la même société de test.
2. Dans le répertoire parent de `public_html`, créer `ace-billing` avec accès réservé au compte PHP (0700). Y copier le modèle sous le nom `config.php` (0600). Le remplir directement sur l’hébergement. Le processus PHP doit pouvoir créer le verrou et écrire les jetons dans ce dossier.
3. Renseigner le courriel Intuit vérifié de l’administrateur et les courriels autorisés en minuscules. Tous les employés de cette liste peuvent lire les clients et les tarifs ainsi que consulter, créer et envoyer des documents pour la société connectée. Retirer une adresse de la liste coupe l’accès aux requêtes suivantes.
4. Confirmer les codes de taxe de vente du catalogue, les devises et les prix avec la personne responsable. Configurer le code de repli uniquement s’il convient à tous les articles sans code. Activer la carte seulement si la société accepte effectivement les paiements en ligne.
5. L’administrateur ouvre `/billing/?a=connect`, choisit la société correspondante et autorise l’application. Chaque employé utilise ensuite le bouton de connexion personnel.
6. En environnement de test, vérifier le refus d’un compte hors liste, la consultation d’une ancienne facture, le calcul des taxes et du solde, puis la création et l’envoi d’une facture et d’une estimation à une boîte de test. Vérifier les options de paiement présentées au destinataire et le rapprochement du solde dans QuickBooks.
7. Pour la production, utiliser une configuration privée et un répertoire de jetons ne contenant aucune connexion de test. Renseigner les clés de production, le realm approuvé, l’environnement `production` et renouveler le consentement de l’administrateur.

Les coordonnées bancaires et les cartes sont saisies chez Intuit. Aucun formulaire public ne recherche une facture par numéro ou courriel.

La connexion nécessite l’extension PHP OpenSSL. Billing chiffre les jetons avec AES-256-GCM. La clé et le fichier chiffré sont créés dans le répertoire privé. Les sauvegardes doivent protéger ces deux fichiers ainsi que la configuration. L’administrateur peut révoquer l’accès des employés au compte connecté depuis `/billing/?a=disconnect`. Les factures et les clients demeurent dans QuickBooks.
