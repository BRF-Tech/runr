<?php

namespace App\Services\Contracts;

interface KnativeConstants
{
    const HELM_REPO_NAME = 'knative-operator';

    const HELM_REPO_URL = 'https://knative.github.io/operator';

    const HELM_RELEASE = 'knative-operator';

    const HELM_CHART = 'knative-operator/knative-operator';

    const HELM_NAMESPACE = 'knative-operator';

    const TRAEFIK_REPO_NAME = 'traefik';

    const TRAEFIK_REPO_URL = 'https://traefik.github.io/charts';

    const TRAEFIK_RELEASE = 'traefik';

    const TRAEFIK_CHART = 'traefik/traefik';

    // Pinned: 39.x bundles Gateway API v1.4 CRDs, which the safe-upgrades
    // ValidatingAdmissionPolicy of an installed Gateway API >= v1.5 rejects. 43.3.1 bundles
    // no Gateway API CRDs. Existing regions move to it through TraefikChartStep:
    // chart >= 41.0.0 renamed root `logs` to `log`/`accessLog`, and its values schema refuses the
    // old keys a release keeps (TraefikChartValues).
    const TRAEFIK_CHART_VERSION = '43.3.1';

    // kubeVersion of that chart: Helm refuses it on an earlier Kubernetes
    const TRAEFIK_CHART_MIN_K8S_MINOR = 30;

    // Request headers whose name aliases another one (X_Runr_Caller or X.Runr.Caller next to
    // X-Runr-Caller) go before routing, on every entry point. ForwardAuth's authResponseHeaders
    // and customRequestHeaders manage the dash form only, and backends that fold header names
    // into variables (PHP's $_SERVER, CGI, WSGI) would read the alias as the header RunR vouches
    // for (GHSA-rf44-j88r-hh8c, GHSA-x677-9fxg-v5c5). delete, not reject: a client that sends such
    // a header for its own reasons keeps working, as behind nginx. The default of
    // knative.traefikAliasHeadersStrategy (TraefikChartValues::aliasStrategy()). docs/security.md
    const TRAEFIK_ALIAS_HEADERS_STRATEGY = 'delete';

    // The first Traefik that takes it as a global value, for every entry point at once: the
    // chart refuses it on an earlier image. Below v3.7.13 it would also leave request trailers out
    // (GHSA-v67p-phpq-fc8x)
    const TRAEFIK_ALIAS_HEADERS_SINCE = 'v3.7.17';

    // The image RunR runs with that chart: its appVersion or a later patch release of the same
    // minor (v3.8.3 fixes three advisories, and chart 43.3.1 names the one before it), from the reqs
    // mirror of docker.io/traefik like RunR's other third-party images (lib/mirror.sh of
    // BRF-Tech/runr-runtimes): set as the
    // chart's image (KnativeTraefikTrait), pre-pulled by the nodes (config knative.prepull_images)
    // and loaded into Kind by the e2e. KNATIVE_TRAEFIK_IMAGE overrides it (TraefikImage).
    // Changes with TRAEFIK_CHART_VERSION or ahead of it, together with its REQS_IMAGES entry: a
    // region already on the chart gets a later patch release from TraefikImageStep.
    const TRAEFIK_IMAGE = 'ghcr.io/brf-tech/runr/reqs/traefik:v3.8.3';

    // IngressClass owned by the region Traefik; "traefik-knative" when another controller owns "traefik"
    const TRAEFIK_INGRESS_CLASS = 'traefik';

    const TRAEFIK_KNATIVE_INGRESS_CLASS = 'traefik-knative';

    // Queue-proxy sidecar resources (config-deployment, KnativeCRTrait::configDeploymentValues()).
    // Requests: 100m CPU / 100 MiB (100m: a 25m hard limit throttled every proxied request at
    // ~100–250 rps). Quota/capacity math (App\Services\Helpers\ResourceReservation) adds these
    // requests on top of the user container of every Knative Service pod (http / queue trigger).
    const QUEUE_PROXY_CPU_M = 100; // millicores

    const QUEUE_PROXY_MEMORY_MB = 100; // MiB

    // Queue-proxy CPU burst (RunR 0.4.2): every Knative Service RunR renders sets the queue-proxy's
    // CPU *limit* to 1 CPU through this revision annotation (KnativeManifestTrait); its request
    // stays QUEUE_PROXY_CPU_M and memory stays request == limit. The pod may then use
    // user limit + 1 CPU (+ RuntimeClass overhead) while it starts — a Kata VM boots inside that
    // limit, and queue-proxy itself is ready sooner — and proxies with more than 100m under load.
    // Measured on a single-node k3s test VM (scale from zero, Node.js 250m; Kata 3.28.0): runc 2.0 → 1.5 s,
    // Kata CLH 3.9 → 2.7 s.
    // Trade: project pods are Burstable instead of Guaranteed (0.3.8 had pinned request == limit).
    // The burst only uses CPU the node has idle — under contention every pod gets CPU by its
    // request (cpu.weight); nothing more is reserved: the scheduler, ResourceReservation, tenant
    // admission and the organization ceiling (requests.cpu, NamespaceQuotaTrait) count requests.
    // Memory never bursts, so kubelet's eviction order is unchanged in practice; the node's OOM
    // killer ranks project pods like other Burstable pods. config-deployment keeps request ==
    // limit (100m): changing it would roll every Revision; Revisions deployed before 0.4.2 keep
    // that until their next deploy. CronJob pods (schedule trigger) have no queue-proxy.
    const QUEUE_PROXY_CPU_LIMIT_M = 1000; // millicores

    const QUEUE_PROXY_CPU_LIMIT_ANNOTATION = 'queue.sidecar.serving.knative.dev/cpu-resource-limit';

    // Queue consumer Deployment of a queue-trigger project (QueueConsumerManifests), one pod per
    // project, request == limit. Counted once per queue project in quota/capacity math.
    const QUEUE_CONSUMER_CPU_M = 50; // millicores

    const QUEUE_CONSUMER_MEMORY_MB = 64; // MiB

    // Build Jobs in the project namespace (FunctionBuildService, RuntimeImageBuildService): request == limit so
    // they fit a namespace ResourceQuota on limits.* (NamespaceQuotaTrait) without relying on the
    // LimitRange defaults. Kaniko does the build; copy-src is the init container that lays out
    // the build context.
    const BUILD_CPU_M = 1000; // millicores

    const BUILD_MEMORY_MB = 2048; // MiB

    const BUILD_INIT_CPU_M = 50;   // millicores

    const BUILD_INIT_MEMORY_MB = 64;   // MiB
}
