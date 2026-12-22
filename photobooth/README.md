# Local development photos

Photos in `media/processed_full/` appear in the gallery at http://localhost:4200/.
This folder mirrors the Photobooth-App upload folder in production. Its contents are ignored by Git
and are never part of the deployment artifact.

Generate non-personal sample events (and reset local event data) with:

    docker compose run --rm samples
