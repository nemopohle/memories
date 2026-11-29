# Nextcloud for familie.nemo.info with this Memories fork built in.
# Build context is the repository root:
#   docker build -f deploy/Dockerfile .

# ---------------------------------------------------------------- app build
FROM node:24-bookworm AS app

RUN apt-get update \
    && apt-get install -y --no-install-recommends php-cli wget unzip patch \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /src

# Dependencies first, so they stay cached while only the code changes
COPY package.json package-lock.json ./
COPY patches ./patches
RUN npm ci --no-audit --no-fund

COPY . .
RUN bash scripts/patch-external.sh \
    && rm -f js/* \
    && npm run build

# Same file set as scripts/bundle.sh, plus exiftool and go-vod
RUN mkdir -p /out/memories \
    && cp -R appinfo l10n img js lib templates COPYING README.md CHANGELOG.md exiftest* composer* /out/memories \
    && cd /out/memories \
    && sh /src/scripts/get-bin-ext.sh \
    && mkdir .git \
    && echo "Nextcloud does not update apps with a .git folder from the App Store, so upstream Memories never replaces this fork." > .git/README

# ---------------------------------------------------------------- runtime
FROM nextcloud:34-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg ghostscript \
    && rm -rf /var/lib/apt/lists/*

# Keep Apache small on this 4 GB server
COPY deploy/apache-mpm.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY deploy/apache-keepalive.conf /etc/apache2/conf-enabled/zz-keepalive.conf

# The app ships in the image and is copied into custom_apps on start,
# because /var/www/html is a volume that would hide files baked in there.
COPY --from=app --chown=www-data:www-data /out/memories /usr/src/memories
COPY --chmod=755 deploy/install-memories.sh /usr/local/bin/install-memories
COPY --chmod=755 deploy/hooks/ /docker-entrypoint-hooks.d/
