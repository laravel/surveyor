# Changelog

All notable changes to this project will be documented in this file.

## v0.4.6 - 2026-12-23

### What's Changed

* Read property docblocks with the imports of the class they're on by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/156
* Read squashed schemas, raw SQL and helper methods in migrations by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/157
* Type partly loaded relations, counts and props that are optional in one branch by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/158

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.4.5...v0.4.6

## v0.4.5 - 2026-12-23

### What's Changed

* Read date, year and uuid columns from migrations without a server by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/155

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.4.4...v0.4.5

## v0.4.4 - 2026-12-23

### What's Changed

* Track the columns a query selects and the attributes assigned to a model by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/154

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.4.3...v0.4.4

## v0.4.3 - 2026-12-23

### What's Changed

* Fix types lost in branches, closures and helpers that send a response by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/151
* Keep what a model's code says when its table can't be read by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/152
* Read a model's columns from the migrations without a database by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/153

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.4.2...v0.4.3

## v0.4.2 - 2026-12-23

### What's Changed

* Read enum methods, and say what a pivot holds by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/150

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.4.1...v0.4.2

## v0.4.1 - 2026-12-23

### What's Changed

* Skip method bodies when only a file's names are needed by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/148
* Match types to what an app really sends by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/149

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.4.0...v0.4.1

## v0.4.0 - 2026-12-23

### What's Changed

* Resolve Inertia::once() and Inertia::deepMerge() props by [@officialasishkumar](https://github.com/officialasishkumar) in https://github.com/laravel/surveyor/pull/114
* Make type modifiers return a copy by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/126
* Don't turn a partly unknown concatenation into a literal by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/130
* Fix nested array key assignment and `unset()` by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/129
* Keep keys optional when a branch returns `[]` by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/128
* Resolve a trait method's docblock with the trait's imports by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/127
* Bind the model through Eloquent's generic return types by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/131
* Add `AnalyzedCache::pruneUntouched()` by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/135
* Read validation rule objects by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/133
* Resolve `Foo::class` as a class-string by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/132
* Keep Inertia prop values through chained calls by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/134
* Keep vendor results between tests by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/136
* Type every branch, and read what resources wrap by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/137
* Bring the rest of the type inference stack into main by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/147

### New Contributors

* [@officialasishkumar](https://github.com/officialasishkumar) made their first contribution in https://github.com/laravel/surveyor/pull/114

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.3.3...v0.4.0

## v0.3.3 - 2026-12-23

### What's Changed

* Update composer.lock by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/121
* Keep unquoted array shape keys named like pseudo-types by [@Priyank57](https://github.com/Priyank57) in https://github.com/laravel/surveyor/pull/124
* Skip non-type array values when looking for resource types by [@Priyank57](https://github.com/Priyank57) in https://github.com/laravel/surveyor/pull/125

### New Contributors

* [@Priyank57](https://github.com/Priyank57) made their first contribution in https://github.com/laravel/surveyor/pull/124

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.3.2...v0.3.3

## v0.3.2 - 2026-12-09

### What's Changed

* Preserve resource payloads through Inertia and method calls by [@fouteox](https://github.com/fouteox) in https://github.com/laravel/surveyor/pull/90
* Keep the keys of a method call spread or merged into an array by [@mjovanovski709](https://github.com/mjovanovski709) in https://github.com/laravel/surveyor/pull/93
* Fix static analysis by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/110
* Fix inertia prop mutations by [@bakerkretzmar](https://github.com/bakerkretzmar) in https://github.com/laravel/surveyor/pull/102
* Fix ternary analysis mutating conditions by [@bakerkretzmar](https://github.com/bakerkretzmar) in https://github.com/laravel/surveyor/pull/100
* Fix `match` expression return types by [@bakerkretzmar](https://github.com/bakerkretzmar) in https://github.com/laravel/surveyor/pull/101
* Resolve accessors a model inherits from a trait or a parent class by [@mjovanovski709](https://github.com/mjovanovski709) in https://github.com/laravel/surveyor/pull/111
* Fix/json serializable scalar 62 by [@malekkadri](https://github.com/malekkadri) in https://github.com/laravel/surveyor/pull/103
* Resolve a static method a facade declares itself by [@mjovanovski709](https://github.com/mjovanovski709) in https://github.com/laravel/surveyor/pull/112
* Resolve PHPDoc array-key as integer or string by [@fouteox](https://github.com/fouteox) in https://github.com/laravel/surveyor/pull/89
* Resolve the remaining PHPDoc pseudo-types by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/113
* Move a class's surface when only its docblocks change by [@timacdonald](https://github.com/timacdonald) in https://github.com/laravel/surveyor/pull/119

### New Contributors

* [@fouteox](https://github.com/fouteox) made their first contribution in https://github.com/laravel/surveyor/pull/90
* [@mjovanovski709](https://github.com/mjovanovski709) made their first contribution in https://github.com/laravel/surveyor/pull/93
* [@malekkadri](https://github.com/malekkadri) made their first contribution in https://github.com/laravel/surveyor/pull/103
* [@timacdonald](https://github.com/timacdonald) made their first contribution in https://github.com/laravel/surveyor/pull/119

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.3.1...v0.3.2

## v0.3.1 - 2026-11-03

### What's Changed

* Drop Laravel 11 add PHP 8.2 to test matrix by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/82
* Composer dependency audit by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/83
* Fix type inversion when removing a non-matching condition type by [@Button99](https://github.com/Button99) in https://github.com/laravel/surveyor/pull/74
* Fix static analysis branch in workflow by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/84
* Bump phpstan to level 5 and fix errors by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/85
* Guard unary minus against non-numeric types by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/86
* Bump phpstan to level 2 by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/87
* Remove security policy in favor of the org-wide default by [@pushpak1300](https://github.com/pushpak1300) in https://github.com/laravel/surveyor/pull/94
* Bump shivammathur/setup-php from 2.37.2 to 2.40.0 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/96
* Bump symfony/yaml from 8.1.2 to 8.1.10 by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/105
* Bump symfony/http-foundation from 8.1.4 to 8.1.10 by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/104
* Security updates by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/109

### New Contributors

* [@pushpak1300](https://github.com/pushpak1300) made their first contribution in https://github.com/laravel/surveyor/pull/94

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.3.0...v0.3.1

## v0.3.0 - 2026-08-22

### What's Changed

* Stop Type::union marking its arguments nullable in place by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/75
* Make analysis deterministic by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/76
* Recognize ignore markers during analysis by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/77
* Validate cached analyses against dependency surfaces by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/78
* Update benchmarks by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/80
* Type union regression test by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/81

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.8...v0.3.0

## v0.2.8 - 2026-08-18

### What's Changed

* Resolve Eloquent attributes built with Attribute::get() or new Attribute() by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/67
* Type singular model relations as nullable by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/70
* Resolve ternary branches instead of the compared value by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/71
* Invalidate the analysis cache per file by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/72
* Stop string literals from becoming class types by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/73

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.7...v0.2.8

## v0.2.7 - 2026-08-12

### What's Changed

* Add Dependabot cooldown of 5 days by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/surveyor/pull/51
* Enable Dependabot auto-merge by [@nunomaduro](https://github.com/nunomaduro) in https://github.com/laravel/surveyor/pull/52
* Bump actions/checkout from 6.0.2 to 6.0.3 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/53
* Bump shivammathur/setup-php from 2.37.1 to 2.37.2 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/55
* Bump actions/checkout from 6.0.3 to 7.0.0 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/57
* Bump actions/checkout from 7.0.0 to 7.0.1 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/61
* fix: resolve array cast to ArrayType instead of ArrayShapeType by [@alaminfirdows](https://github.com/alaminfirdows) in https://github.com/laravel/surveyor/pull/60
* Fix analyzer state when given an empty path by [@Button99](https://github.com/Button99) in https://github.com/laravel/surveyor/pull/63
* Plethora of performance improvements by [@ryangjchandler](https://github.com/ryangjchandler) in https://github.com/laravel/surveyor/pull/65
* `composer update` by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/66

### New Contributors

* [@alaminfirdows](https://github.com/alaminfirdows) made their first contribution in https://github.com/laravel/surveyor/pull/60
* [@Button99](https://github.com/Button99) made their first contribution in https://github.com/laravel/surveyor/pull/63

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.6...v0.2.7

## v0.2.6 - 2026-06-02

### What's Changed

* Fix PHP warning when a cached dependency file no longer exists by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/50

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.5...v0.2.6

## v0.2.5 - 2026-05-23

### What's Changed

* Bump shivammathur/setup-php from 2.37.0 to 2.37.1 in the github-actions group by [@dependabot](https://github.com/dependabot)\[bot\] in https://github.com/laravel/surveyor/pull/45
* Resolve Inertia special prop types (defer, optional, lazy, always, merge) by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/48
* Allow [@var](https://github.com/var) docblocks on array items to override inferred type by [@JasBogans](https://github.com/JasBogans) in https://github.com/laravel/surveyor/pull/41
* Run tests in parallel by default by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/49

### New Contributors

* [@dependabot](https://github.com/dependabot)\[bot\] made their first contribution in https://github.com/laravel/surveyor/pull/45
* [@JasBogans](https://github.com/JasBogans) made their first contribution in https://github.com/laravel/surveyor/pull/41

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.4...v0.2.5

## v0.2.4 - 2026-05-18

### What's Changed

* Analyze interfaces and harden class analysis by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/40
* Fix method resolution for names that are PHP type keywords by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/43
* Fix Eloquent builder method resolution via [@mixin](https://github.com/mixin) and integer range types by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/44
* Pin GitHub Actions to commit SHAs and add Dependabot config by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/42
* Fix generics propagation through Eloquent Builder method chains by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/46

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.3...v0.2.4

## v0.2.3 - 2026-05-07

### What's Changed

* Treat corrupted disk cache files as a miss by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/36
* Preserve associative keys when resolving compact() by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/37
* Don't union AnonymousResourceCollection into Resource::collection() return type by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/38

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.2...v0.2.3

## v0.2.2 - 2026-05-06

### What's Changed

* Resolve facades to their root class for method reflection by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/35

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.1...v0.2.2

## v0.2.1 - 2026-05-04

### What's Changed

* Expose class-level [@property](https://github.com/property) docblock tags as properties by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/34

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.2.0...v0.2.1

## v0.2.0 - 2026-05-04

### What's Changed

* Create CHANGELOG.md by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/31
* \[0.x\] Bump checkout action by [@jackbayliss](https://github.com/jackbayliss) in https://github.com/laravel/surveyor/pull/33
* Analyze API resource responses by [@joetannenbaum](https://github.com/joetannenbaum) in https://github.com/laravel/surveyor/pull/32

### New Contributors

* [@jackbayliss](https://github.com/jackbayliss) made their first contribution in https://github.com/laravel/surveyor/pull/33

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.1.10...v0.2.0

## \[Unreleased\]

## \[v0.1.10\] - 2026-04-30

### What's Changed

* Handle inline variable assignments inside arrays by @bakerkretzmar in https://github.com/laravel/surveyor/pull/30

### New Contributors

* @bakerkretzmar made their first contribution in https://github.com/laravel/surveyor/pull/30

**Full Changelog**: https://github.com/laravel/surveyor/compare/v0.1.9...v0.1.10
