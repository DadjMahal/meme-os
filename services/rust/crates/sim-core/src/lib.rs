//! Deterministic simulation core: fill model + replay engine.
//!
//! Hard rules for this crate (reviewed by lead, see AGENTS.md "Protected paths"):
//!   1. Pure functions of (events, config). No wall clock, no I/O, no threads, no global RNG.
//!   2. Integer money math only. Every rounding direction is explicit and conservative.
//!   3. Ordered containers only (BTreeMap/Vec) - iteration order must not depend on hashing.
//!   4. Behaviour changes => new MODEL_VERSION / ENGINE_VERSION, old versions stay reproducible.
#![forbid(unsafe_code)]

pub mod fill;
pub mod replay;
