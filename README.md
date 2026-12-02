# PPMS — Production Process Monitoring & Traceability System

CodeIgniter 4 / PHP · MySQL 8 · Bootstrap 5 · DataTables · Cytoscape.js · Shield.

Web and REST backend implementation of the PPMTS v1.2 plan. Flutter is intentionally excluded.

## Quick start

- composer install
- Copy .env.example to .env and set your own MySQL credentials.
- php spark migrate --all
- php spark db:seed PpmCatalogSeeder
- php tools/assets.php
- Provision an administrator using the protected ppm:user command.
- php spark serve

Read [the implementation and deployment guide](docs/IMPLEMENTATION.md) for exact setup, permissions, API contracts, tests, and remaining acceptance requirements. The included source-document catalog is draft-only and must be reviewed and published before use. Successful personnel submission creates official data; optional reviews never delay posting.
