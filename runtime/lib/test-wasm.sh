# WebAssembly e2e (runwasi / Spin on containerd).
#
# cmd_test_wasm      — `ci.sh test-wasm [cmd_test flags]`: Kind + Knative (cmd_test) running only the
#                      WebAssembly suite (test:e2e --suite=wasm, E2eTestWasmTrait): installs the spin
#                      shim into the Kind nodes through the API (WasmInstallService: wasm-installer
#                      DaemonSet, containerd config, RuntimeClass wasmtime-spin-v2, Knative features),
#                      deploys the Rust, Go and JavaScript examples of examples/wasm as wasm-rust /
#                      wasm-js 4.2 and wasm-go 4.1 functions, and wasm-rust 4.1's starter (build Job →
#                      Spin OCI artifact in the region registry), calls them, prints the cold start after scale-to-zero
#                      (WASM_COLD_STARTS runs, default 3, with the median), then deletes them and
#                      uninstalls WebAssembly support.
# prepare_wasm_e2e   — D-Bus in the Kind nodes and the image of RunR's Spin shim loaded into them
#                      (kind_load_wasm_shim), pulls the build images the suite deploys with
#                      (WASM_E2E_IMAGES) as BRF-Tech/runr-runtimes publishes them (the tags pinned in
#                      runtime-images.sh, the versions of the built-in catalog), loads them into the
#                      Kind cluster (the build Job's image) and copies examples/wasm into the API
#                      container (/tmp/runr-examples/wasm).
#
# KIND_LOCK          — one Kind cluster at a time on a shared host: defaults to /tmp/runr-kind.lock here
#                      (the lock test-runtimes uses; see acquire_kind_lock in test-runtimes.sh).
# WASM_E2E_IMAGES    — build images to prepare, LANG:VERSION (default "rust:4.1 rust:4.2 go:4.1 js:4.2",
#                      with the pins of runtime-images.sh: what the suite deploys).

# kind_nodes_dbus CLUSTER — D-Bus in the Kind nodes. With the kubelet's systemd cgroup driver the
# Spin shim creates its containers' cgroups through systemd, over D-Bus; Kind's node image runs
# systemd without D-Bus, so every Wasm pod sandbox failed ("cgroup error: systemd error: dbus
# error"). A regular node runs D-Bus; the Kind nodes get it here.
kind_nodes_dbus() {
  local cluster="$1" node
  for node in $(kind get nodes --name "$cluster"); do
    docker exec "$node" test -S /run/dbus/system_bus_socket 2>/dev/null && continue
    if docker exec "$node" bash -ceu '
      export DEBIAN_FRONTEND=noninteractive
      apt-get update -qq >/dev/null
      apt-get install -y -qq --no-install-recommends dbus >/dev/null
      systemctl start dbus.socket dbus.service' >/dev/null 2>&1; then
      echo "  ${node}: D-Bus running"
    else
      echo -e "  ${YELLOW}${node}: D-Bus could not be installed (Wasm pod sandboxes there fail)${NC}"
    fi
  done
}

# kind_load_wasm_shim CLUSTER — the image of the Spin shim RunR installs (runtime/wasm-shim-spin,
# ghcr.io/brf-tech/runr/containerd-shim-spin:<version>) into the Kind nodes, where the wasm-installer's init
# container takes it from. A local image of that version is used as it is (its tag changes with
# every change of the build); otherwise it is pulled, or built (ci.sh wasm-shim: a full Rust build).
# The pulled image is the published multi-platform one: kind_load_image (test.sh) loads the nodes'
# platform. When it cannot be loaded, the installer's node pulls it (the tag is not `latest`).
kind_load_wasm_shim() {
  local cluster="$1" tag
  tag="$(wasm_shim_image)"
  if docker image inspect "$tag" >/dev/null 2>&1; then
    echo "  Spin shim image: ${tag} (local)"
  elif docker pull -q "$tag" >/dev/null 2>&1; then
    echo "  Spin shim image: ${tag} (pulled)"
  else
    echo "  Spin shim image: ${tag} — building it (Rust build of containerd-shim-spin)..."
    docker build -q --pull -t "$tag" "${SCRIPT_DIR}/wasm-shim-spin" >/dev/null
  fi
  if kind_load_image "$tag" "$cluster"; then
    echo "  ${tag} loaded into kind/${cluster}"
  else
    echo "  ${tag}: not loaded (the installer's node pulls it)"
  fi
}

prepare_wasm_e2e() {
  local cluster="$1"
  local images="${WASM_E2E_IMAGES:-rust:${WASM_RUNTIME_VERSION} rust:${WASM_NEXT_VERSION} go:${WASM_RUNTIME_VERSION} js:${WASM_NEXT_VERSION}}"

  echo ""
  echo "Preparing the WebAssembly e2e..."
  if [ -n "$cluster" ]; then
    kind_nodes_dbus "$cluster"
    kind_load_wasm_shim "$cluster"
  fi
  local spec tag
  for spec in $images; do
    tag="$(wasm_runtime_image "${spec%%:*}" "${spec#*:}")"
    echo "  build image:"
    runtime_image_ready "$tag" || return 1
    if [ -n "$cluster" ]; then
      # a pulled multi-platform image: kind_load_image (test.sh) loads the nodes' platform
      if kind_load_image "$tag" "$cluster"; then
        echo "  ${tag} loaded into kind/${cluster}"
      else
        echo "  ${tag}: not loaded (the build Job's node pulls it)"
      fi
    fi
  done

  # prepare_runtime_e2e copied examples/runtimes to /tmp/runr-examples; the Wasm examples go next to them
  docker compose exec -T api rm -rf /tmp/runr-examples/wasm >/dev/null 2>&1 || true
  docker compose cp "${SCRIPT_DIR}/../examples/wasm" api:/tmp/runr-examples/wasm
  echo "  examples/wasm → api:/tmp/runr-examples/wasm"
}

cmd_test_wasm() {
  export KIND_LOCK="${KIND_LOCK:-/tmp/runr-kind.lock}"
  # cmd_test runs prepare_wasm_e2e for --suite=wasm (step 4c of test.sh)
  cmd_test --suite=wasm "$@"
}
