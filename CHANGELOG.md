# Changelog — PayPlug × FunnelKit One-Click Upsell Connector

## Unreleased

Première version fonctionnelle : One-Click Upsell FunnelKit opérationnel de
bout en bout avec la passerelle carte PayPlug, validé en environnement QA
(client connecté le 14/09/2026, checkout invité le 16/09/2026 — voir
SPEC-TECHNIQUE.md §13). Implémentée en un seul jet, en cinq mécanismes :

1. **Tokenisation forcée au paiement parent** — `save_card` et `force_3ds`
   forcés sur le paiement initial (même combinaison que le module pour les
   abonnements), pour que la charge d'upsell suivante soit un MIT
   (`initiator=MERCHANT`) exempté de SCA. Clé de session WFOCU (`wfocu-si`)
   ajoutée au `return_url` pour retrouver le funnel au retour de paiement.
2. **Initiation du funnel au retour de la page de paiement** — rattrapage
   manuel de la sélection d'offre (`WFOCU_Public::maybe_redirect_to_upsell()`)
   sur la page order-received, avec confirmation en direct auprès de PayPlug
   si l'IPN n'est pas encore arrivée.
3. **Gel puis rejeu de l'IPN** pendant le déroulé du funnel en mode
   "batching", pour éviter qu'une notification asynchrone ne vienne
   perturber la commande parente en cours de funnel.
4. **Classe de charge PayPlug pour le moteur WFOCU**
   (`WFOCU_Gateway_Integration_Payplug`) : jeton de carte (client connecté ou
   alias invité), débit de l'offre (nouvelle commande ou batching) avec
   verrou anti-double-débit, remboursement, affichage admin.
5. **Correctifs CSS** des deux conflits entre le checkout FunnelKit et le
   widget de paiement intégré PayPlug (icônes de schéma de carte masquées à
   tort, boutons radio internes affichés à tort).

Dépendance restante bloquante côté FunnelKit : `payplug` doit être ajouté à
la liste blanche codée en dur de `WFOCU_Gateways::get_supported_gateways()`
(funnel-builder-pro v3.14.0) — non fonctionnel tant que ce n'est pas fait
côté éditeur.
