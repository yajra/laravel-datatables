## [13.4.2](https://github.com/yajra/laravel-datatables/compare/v13.4.1...v13.4.2) (2026-12-26)


### Performance Improvements

* group global search columns of the same relation into one sub-query ([#3299](https://github.com/yajra/laravel-datatables/issues/3299)) ([209ec88](https://github.com/yajra/laravel-datatables/commit/209ec883125e8132b3ff448e10197b9880cba96f)), closes [#2519](https://github.com/yajra/laravel-datatables/issues/2519)

## [13.4.1](https://github.com/yajra/laravel-datatables/compare/v13.4.0...v13.4.1) (2026-12-26)


### Bug Fixes

* compare collection values before display escaping in search ([#2903](https://github.com/yajra/laravel-datatables/issues/2903)) ([a0ebf67](https://github.com/yajra/laravel-datatables/commit/a0ebf679409bb6db160b925054d810440b348450)), closes [#2901](https://github.com/yajra/laravel-datatables/issues/2901)

# [13.4.0](https://github.com/yajra/laravel-datatables/compare/v13.3.4...v13.4.0) (2026-12-26)


### Bug Fixes

* keep to-many relation ordering fields out of parent rows ([#3314](https://github.com/yajra/laravel-datatables/issues/3314)) ([800b57d](https://github.com/yajra/laravel-datatables/commit/800b57d5e392ea9e81ce98949b949b35a8626d2f))
* preserve parent keys in constrained relation searches ([16fb899](https://github.com/yajra/laravel-datatables/commit/16fb8999d92736259a0cf4d10c5955824f26281c))
* respect eager-load constraints in global relation searches ([e85e7b7](https://github.com/yajra/laravel-datatables/commit/e85e7b7dc87dbce26fe15c3124a893c11030afa9))


### Features

* add HasManyDeep relationship support for filtering and ordering ([#3318](https://github.com/yajra/laravel-datatables/issues/3318)) ([ce032b5](https://github.com/yajra/laravel-datatables/commit/ce032b5caa3ccc19f52fa6b239440816c4a6dfb8)), closes [#3261](https://github.com/yajra/laravel-datatables/issues/3261)

## [13.3.4](https://github.com/yajra/laravel-datatables/compare/v13.3.3...v13.3.4) (2026-12-22)


### Bug Fixes

* keep the alias and the eager load constraints when searching a to-many relation ([384241a](https://github.com/yajra/laravel-datatables/commit/384241a549f9566b4d125ede33b243172d2d51d6))
* order a to-many relation by the related rows it is eager loaded with ([88c991a](https://github.com/yajra/laravel-datatables/commit/88c991a5a29a14351a0c74fe79168fad3065cd0b))
* order by the related rows that match the search of the relation ([a0105e6](https://github.com/yajra/laravel-datatables/commit/a0105e6e9ed4f1035d4d1705021f9f1b37404937))
* order the records with the same value of a to-many relation by their key ([4518b7a](https://github.com/yajra/laravel-datatables/commit/4518b7a65a341d5904eefd859624f5d179f7c6ad))
* preserve distinct pagination and eager-load constraints when ordering relations ([7e51cc5](https://github.com/yajra/laravel-datatables/commit/7e51cc51aa3ec01bfc27b38c45e32c20ff21ffec))
* reconcile to-many relation searches with master ([7b76285](https://github.com/yajra/laravel-datatables/commit/7b762854722a9d5e36970afbe711ea3accdc8cc8))
* return a record once when ordering by a column of a to-many relation ([0445e54](https://github.com/yajra/laravel-datatables/commit/0445e5465e301942c2c4537370ce7cc106a625fb))
* return a record once when searching a column of a to-many relation ([491effe](https://github.com/yajra/laravel-datatables/commit/491effefef44119e01f11dd2ecb8aaa4bd3a6636))

## [13.3.3](https://github.com/yajra/laravel-datatables/compare/v13.3.2...v13.3.3) (2026-12-22)


### Bug Fixes

* cap page length at 100 rows by default ([#3312](https://github.com/yajra/laravel-datatables/issues/3312)) ([f0e5754](https://github.com/yajra/laravel-datatables/commit/f0e5754f9cac75a725506d1a09a823c0e91876e7))
* enforce column blacklists on qualified searches and ordering ([#3311](https://github.com/yajra/laravel-datatables/issues/3311)) ([916334a](https://github.com/yajra/laravel-datatables/commit/916334ac2e8fbf00f4b25086e83c3b9226cae041))
* normalize columnControl search values to prevent TypeError in filterColumn ([#3286](https://github.com/yajra/laravel-datatables/issues/3286)) ([e042867](https://github.com/yajra/laravel-datatables/commit/e042867702de03c756c3894659cbdf0c62923ea0))
* require opt-in and limit regex searches on collections ([#3313](https://github.com/yajra/laravel-datatables/issues/3313)) ([1c6578c](https://github.com/yajra/laravel-datatables/commit/1c6578ca66c60d520426f9a0e98c01ea1e14cdee))


### Performance Improvements

* optimize eager-loaded relation processing ([#3296](https://github.com/yajra/laravel-datatables/issues/3296)) ([ff5add2](https://github.com/yajra/laravel-datatables/commit/ff5add270c6901aaf06432ecfe6e8b85d0f18f47))

## [13.3.2](https://github.com/yajra/laravel-datatables/compare/v13.3.1...v13.3.2) (2026-11-27)


### Bug Fixes

* match SQLite table qualifiers case-insensitively ([dfff334](https://github.com/yajra/laravel-datatables/commit/dfff3341578891e5a7fe33e4e29d61561359359e))
* preserve nested search across polymorphic types ([5b6d795](https://github.com/yajra/laravel-datatables/commit/5b6d7954bd50b12f457e4e596358f3fb6558bf7e))
* preserve table-qualified Eloquent relation searches ([3ee68a8](https://github.com/yajra/laravel-datatables/commit/3ee68a8c8df484aed8ee211a539a6605cdb2f3bd))
* validate eager-loaded relation paths during search ([19eae89](https://github.com/yajra/laravel-datatables/commit/19eae89584fe734ac188364081ab89864441ebff))

## [13.3.1](https://github.com/yajra/laravel-datatables/compare/v13.3.0...v13.3.1) (2026-09-15)


### Bug Fixes

* match a relation against the eager loads segment by segment ([788b5d7](https://github.com/yajra/laravel-datatables/commit/788b5d73b3dae58a133f480d6545f4ee6c15b74e))
* resolve eager loaded relations written in snake case ([6c4a785](https://github.com/yajra/laravel-datatables/commit/6c4a785ee00f9d2ebd2c219e6dc869677f661696)), closes [#2324](https://github.com/yajra/laravel-datatables/issues/2324)
* resolve nested relations written in snake case ([5632486](https://github.com/yajra/laravel-datatables/commit/56324869df166ecd4f767aacca1f250da2c9e080))

# [13.3.0](https://github.com/yajra/laravel-datatables/compare/v13.2.0...v13.3.0) (2026-08-26)


### Bug Fixes

* scope the datatables request so its state does not outlive a request ([4eae92f](https://github.com/yajra/laravel-datatables/commit/4eae92f87bef25839a26a71bb7b756f44dbb937d))
* share the datatables request instance under its class name ([99e5db2](https://github.com/yajra/laravel-datatables/commit/99e5db2a91e99f06d153bca3b190a61085e67a93))


### Features

* add a max_length config to cap the records per request ([b0dc99a](https://github.com/yajra/laravel-datatables/commit/b0dc99a842826b8966a1e0d334c913e2f14fb65f)), closes [#2493](https://github.com/yajra/laravel-datatables/issues/2493) [#1597](https://github.com/yajra/laravel-datatables/issues/1597)
* allow ignoring the max_length cap ([a7cff68](https://github.com/yajra/laravel-datatables/commit/a7cff68a7ccda242c233c27b5c1a6db871174dc3))

# [13.2.0](https://github.com/yajra/laravel-datatables/compare/v13.1.6...v13.2.0) (2026-08-14)


### Bug Fixes

* keep the relation constraints when joining an eager loaded relation ([dd6c591](https://github.com/yajra/laravel-datatables/commit/dd6c5910a073d8ff41149d4ad4ead35a1af0fa52)), closes [#1325](https://github.com/yajra/laravel-datatables/issues/1325)


### Features

* add processWith() to run a callback on each row before processing ([75e229f](https://github.com/yajra/laravel-datatables/commit/75e229f3dee292246a1ff68fa3039fa6a1acd154)), closes [#2862](https://github.com/yajra/laravel-datatables/issues/2862)


### Performance Improvements

* resolve collection sort columns once instead of per comparison ([25c92ac](https://github.com/yajra/laravel-datatables/commit/25c92acf542ba16c3027b1026eb04d155b2b6475)), closes [#1437](https://github.com/yajra/laravel-datatables/issues/1437)

## [13.1.6](https://github.com/yajra/laravel-datatables/compare/v13.1.5...v13.1.6) (2026-07-31)


### Bug Fixes

* crash when searchPanes request includes an unregistered column ([94bed03](https://github.com/yajra/laravel-datatables/commit/94bed039811fd77acb65f5df45e10b0c077ec681))

## [13.1.5](https://github.com/yajra/laravel-datatables/compare/v13.1.4...v13.1.5) (2026-07-03)


### Bug Fixes

* avoid double wildcarding column search keywords ([f6ef379](https://github.com/yajra/laravel-datatables/commit/f6ef3794118be4e56c68bf6c57bcb797e1e1b8ed))
* handle schema-qualified eloquent table searches ([a0516eb](https://github.com/yajra/laravel-datatables/commit/a0516ebdf46570b3c5c6a278ca0ded890bc5d9a8))
* type schema-qualified table search helper ([25622d2](https://github.com/yajra/laravel-datatables/commit/25622d28fc19c803357b593163843fcf39262fcf))

## [13.1.4](https://github.com/yajra/laravel-datatables/compare/v13.1.3...v13.1.4) (2026-07-03)


### Bug Fixes

* allow non-latin characters in column names ([8cdb6c8](https://github.com/yajra/laravel-datatables/commit/8cdb6c84f1f92d1f88f52eab74444127d9c30378))
* **security:** pass HTTP request to API resources ([0a1aa50](https://github.com/yajra/laravel-datatables/commit/0a1aa50b3932158a32c8b2723827164cc7c40a47))

## [13.1.3](https://github.com/yajra/laravel-datatables/compare/v13.1.2...v13.1.3) (2026-06-30)


### Bug Fixes

* **processor:** prevent duplicate format() call and pass null for missing columns ([365137c](https://github.com/yajra/laravel-datatables/commit/365137c8badfe1e0ef68258fe51c6e0980176bd1))
* **query:** honor searchable flag in ColumnControl search ([4c92c10](https://github.com/yajra/laravel-datatables/commit/4c92c1029c4462b60aec490e34e5e4a24f937d7d))

## [13.1.2](https://github.com/yajra/laravel-datatables/compare/v13.1.1...v13.1.2) (2026-05-19)


### Bug Fixes

* column array notation [#3282](https://github.com/yajra/laravel-datatables/issues/3282) ([edfcb7e](https://github.com/yajra/laravel-datatables/commit/edfcb7e73f59c2e837a329093772065349cecb59))

## [13.1.1](https://github.com/yajra/laravel-datatables/compare/v13.1.0...v13.1.1) (2026-05-16)


### Bug Fixes

* replace fragile denylist with allowlist for column name validation ([ce833c2](https://github.com/yajra/laravel-datatables/commit/ce833c2a5034fcf5609c8c059b90aab1ef38e4b2))

# [13.1.0](https://github.com/yajra/laravel-datatables/compare/v13.0.0...v13.1.0) (2026-05-15)


### Bug Fixes

* phpstan offsetAccess.invalidOffset ([be54129](https://github.com/yajra/laravel-datatables/commit/be54129758c02b69549facb3e73eb8a356f456b3))
* sql injection on orderByNullsLast ([58cc635](https://github.com/yajra/laravel-datatables/commit/58cc635569b9e905943dd82ecf5b93bf60edf80e))


### Features

* add context7 configuration file ([1977fea](https://github.com/yajra/laravel-datatables/commit/1977feaa9c9e074a0ab9e68bf3807b10c5c6dab6))
* restore context7 configuration file ([5e5b0b5](https://github.com/yajra/laravel-datatables/commit/5e5b0b5f1e098034e2a1c414b8895f463aad9829))

### v13.0.0 - 2026-03-18

- feat: Laravel 13 Compatibility #3274

[Unreleased]: https://github.com/yajra/laravel-datatables/compare/v13.0.0...master
