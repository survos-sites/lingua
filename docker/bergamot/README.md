# Native EuroNano (Bergamot) for the lingua image

`bergamot_bridge.cpp` and `bergamot.hpp` are copied from ai-tools `cv/native/` (QVAC header, Apache 2.0, see
`LICENSE.qvac`). The Dockerfile's `bergamot` stage compiles the bridge and downloads, checksum-pinned:

- QVAC's native runtime, `@qvac/translation-nmtcpp` 10.0.0 from npm: only `prebuilds/linux-<arch>/qvac__translation-nmtcpp.bare`
  (13.6 MB on x86-64). The ggml CPU backends beside it are not used by Bergamot and are left out.
- The EuroNano Base xx-en INTGEMM model from `qvac/TranslatePsy-EuroNano` at revision `3a5e1e4e…` (42 MB).

Everything lands in `/opt/bergamot` (`BERGAMOT_HOME`), laid out as `App\Translation\BergamotBridge` expects.

The bridge passes `std::string`s to the runtime, so it must be built against the runtime's C++ library: libc++
(`clang++ -stdlib=libc++`). A g++/libstdc++ bridge loads and resolves every symbol, then `bergamotInit` fails with no
reason given.

Measured on fsn1 (AMD EPYC-Milan, 2 CPUs, 2026-11-30): 20 ms per INAH title or description, about 50 texts/s, against
production LibreTranslate's 265 ms (3.8/s). Quality is lower than LibreTranslate's on short, acronym-heavy titles
("Iztacalco unido" -> "United Arab Emirates"), so `euronano-native` stays opt-in: nothing selects it unless a request
names it.
