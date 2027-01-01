# Recette navigateur (Playwright)

Scénarios réels joués dans un navigateur, sur un environnement isolé et des données fictives. Rien ici ne vise la production :
le seed et la remise à zéro n'utilisent que des bases `surgicalhub_*_e2e`, et les e-mails sont captés par Mailpit.

```bash
cd e2e && npm install && npx playwright install chromium firefox webkit
npm run build:front          # bundle de production du commit courant
npm run stack                # MySQL 8 sur E2E_DB_PORT (3342) et Docker requis ; laisser tourner
npm test -- --project=chromium            # toute la recette
npm test -- --project=chromium tests/b-   # un module ; -g "B-07" pour un scénario
npm run report               # results/ → rapport
```

- Chaque exécuteur a sa pile : base, serveurs PHP en mode production, bundle et API sur une même origine, boîte mail.
  `E2E_REUSE=1` redémarre sans reconstruire les bases. `E2E_OFFSET` et `E2E_WORKERS` répartissent les piles entre plusieurs exécutions.
- Avant chaque scénario, la base revient au seed (`stack/seed.php`).
- `scenario({ id, role, pre, expected, tags })` : une ligne du rapport. Les étapes viennent de `step()`.
- Un scénario échoue aussi sur une erreur JavaScript, une réponse 4xx/5xx inattendue (`app.allowed`) ou un appel API répété.
- `@cross` : aussi joué sous Firefox et WebKit. `@mobile` : aussi en smartphone et tablette.
