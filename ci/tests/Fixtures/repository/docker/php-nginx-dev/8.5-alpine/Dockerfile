#+++++++++++++++++++++++++++++++++++++++
# Dockerfile for webdevops/php-nginx-dev:8.5-alpine
#    -- automatically generated  --
#+++++++++++++++++++++++++++++++++++++++

FROM scratch AS blackfire

FROM webdevops/php-nginx:8.5-alpine

RUN --mount=type=bind,from=blackfire,target=/mnt/blackfire-downloads \
    ls /mnt/blackfire-downloads
