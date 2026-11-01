# TALOS Insurance CRM

Independent PHP/MySQL application for insurance offices, with separate platform, office and insured-user access.

## Current source

The `main` branch records the supplied deployed rc9 application. The hosting snapshot includes a 2 GB memory limit in `bin/source-worker.php`. Private configuration, production SQL exports, customer files, keys, source caches and runtime storage are excluded.

Installation and deployment: [README.el.md](README.el.md), [UPGRADE.el.md](UPGRADE.el.md), and [docs/DEPLOYMENT.el.md](docs/DEPLOYMENT.el.md).

## Interface work

The `design/app-interface` branch contains a proposed visual direction in `design/preview.html`, with synthetic presentation data. Its interactive navigation, lists and detail tabs demonstrate appearance, not live backend integration.

The current priority is the visual system and usability of the PHP application. Comparing imported records is a later workstream.

Source control does not deploy changes to the PHP hosting. Previous rc9 validation reports are historical evidence; they are not a fresh test run of this repository.
