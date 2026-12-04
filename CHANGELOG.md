## [1.19.1](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.19.0...v1.19.1) (2026-12-04)

### 🐛 Bug Fixes

* **DP-1298:** identify integrated users by external id (#386) ([cf78be2](https://github.com/HDRUK/cohort-discovery-service-api/commit/cf78be236633adf28c7b5878f0a93c8a949d9b30)), closes [DP-1298](undefinedDP-1298)
* **DP-1309:** stop auditing BUNNY nextjob polls and purge the backlog (#391) ([faed3b4](https://github.com/HDRUK/cohort-discovery-service-api/commit/faed3b438cef7a56783c501222cfffe0de2a10da)), closes [DP-1309](undefinedDP-1309)

## [1.19.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.18.1...v1.19.0) (2026-11-30)

### ✨ Features

* **DP-1204:** list a network's custodians, paged and searchable (#381) ([235ae6d](https://github.com/HDRUK/cohort-discovery-service-api/commit/235ae6d505cc17187716ed454c2530830abc82f3)), closes [DP-1204](undefinedDP-1204)
* **DP-1261:** expose which memberships an IdP manages (#367) ([6cc151a](https://github.com/HDRUK/cohort-discovery-service-api/commit/6cc151a5f556b3e0aae3ca32cab3f08617472b55)), closes [DP-1261](undefinedDP-1261)
* **DP-1277:** scoped feature flag overrides built on Pennant (#377) ([b1c14a6](https://github.com/HDRUK/cohort-discovery-service-api/commit/b1c14a6b3f6dba148acf5692e022f8a294ba4175)), closes [DP-1277](undefinedDP-1277)
* **DP-1278:** enforce collection visibility on query submission (#370) ([14992b6](https://github.com/HDRUK/cohort-discovery-service-api/commit/14992b6cf7f7bd52814d9d798e62b3f3d3799f89)), closes [DP-1278](undefinedDP-1278)

### 🐛 Bug Fixes

* **DP-1125:** return null demographics age when no age is given (#374) ([1911d5e](https://github.com/HDRUK/cohort-discovery-service-api/commit/1911d5ed632ae848c3b9444755c30959af6cb103)), closes [DP-1125](undefinedDP-1125)
* **DP-1276:** use ClaimTrust enum in DecodeJwtIntegratedTest (#369) ([bd85e06](https://github.com/HDRUK/cohort-discovery-service-api/commit/bd85e068ef8c42026b6f190babcf4cae17a6a14c)), closes [DP-1276](undefinedDP-1276)
* **DP-1283:** authorise Horizon with HTTP Basic instead of a query key (#373) ([0091af4](https://github.com/HDRUK/cohort-discovery-service-api/commit/0091af4013bc5bb5474bd5dd6f4a89ea9142eb65)), closes [DP-1283](undefinedDP-1283)
* **DP-1284:** ignore empty concept scans in collection details (#375) ([4f25e28](https://github.com/HDRUK/cohort-discovery-service-api/commit/4f25e28a8aaa1f62897af38562a02a03d0f7b0c8)), closes [DP-1284](undefinedDP-1284)

## [1.18.1](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.18.0...v1.18.1) (2026-11-23)

### 🐛 Bug Fixes

* **DP-1275:** sync Gateway teams sent with integer ids (#368) ([1e838ff](https://github.com/HDRUK/cohort-discovery-service-api/commit/1e838ff9f8542ebab34ded487ff054b031c712ec)), closes [DP-1275](undefinedDP-1275) [Gateway](undefinedGateway)

## [1.18.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.17.0...v1.18.0) (2026-11-19)

### ✨ Features

* **DP-1042:** return collection names in term directory (#365) ([2933271](https://github.com/HDRUK/cohort-discovery-service-api/commit/2933271331642b967a241d9c7e29dc52b9123942)), closes [DP-1042](undefinedDP-1042)
* **DP-1254:** map several IdP values to one workgroup or role (#364) ([b7ae0f9](https://github.com/HDRUK/cohort-discovery-service-api/commit/b7ae0f9e23a58c5b3f6dfc1165d929605564332b)), closes [DP-1254](undefinedDP-1254)

### 🐛 Bug Fixes

* **DP-1078:** queue scheduled concept jobs as distribution tasks (#361) ([efd8ed0](https://github.com/HDRUK/cohort-discovery-service-api/commit/efd8ed03a963bba4adb0789c1c8a5995c32af578)), closes [DP-1078](undefinedDP-1078)
* **DP-1198:** one host per collection, credentials only on show (#363) ([1ef0b5b](https://github.com/HDRUK/cohort-discovery-service-api/commit/1ef0b5b0bcd61fe75efec9350f8f047baf464823)), closes [DP-1198](undefinedDP-1198)
* **DP-1217:** give B-type tasks a longer timeout before auto-fail (#360) ([2c664fb](https://github.com/HDRUK/cohort-discovery-service-api/commit/2c664fbd096fbd34eaf08982abfdd23f21a84428)), closes [DP-1217](undefinedDP-1217)

## [1.17.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.16.0...v1.17.0) (2026-11-03)

### ✨ Features

* **DP-1120:** collection health endpoint (#325) ([9f44db9](https://github.com/HDRUK/cohort-discovery-service-api/commit/9f44db9299f5e4322ff9232ae3382ee1148d40b9)), closes [DP-1120](undefinedDP-1120) [endpoint](undefineddpoint)
* **DP-1120:** collection task history endpoint (#326) ([bcfa549](https://github.com/HDRUK/cohort-discovery-service-api/commit/bcfa5490363174db8854d6926433441a7422d7c7)), closes [DP-1120](undefinedDP-1120) [endpoint](undefineddpoint)
* **DP-1120:** record collection host polls into per-minute ping buckets (#324) ([f548e34](https://github.com/HDRUK/cohort-discovery-service-api/commit/f548e3474bf2cb08321aff7bc9ec4e36d57fae5b)), closes [DP-1120](undefinedDP-1120)
* **DP-1174:** add feature-flagged monthly query rate limit (#349) ([0b666e1](https://github.com/HDRUK/cohort-discovery-service-api/commit/0b666e1e4dce376070749a025085b4f948702fc7)), closes [DP-1174](undefinedDP-1174)
* **DP-1177:** cap pending tasks per collection behind a feature flag (#351) ([27b4add](https://github.com/HDRUK/cohort-discovery-service-api/commit/27b4add188fd82dea3a2ec05c5cfd1b25b1ebf6a)), closes [DP-1177](undefinedDP-1177)
* **DP-1184:** soft delete collections and collection hosts, add restore (#354) ([4a57b5b](https://github.com/HDRUK/cohort-discovery-service-api/commit/4a57b5bd13053237f4d43efb4c4a61a200541683)), closes [DP-1184](undefinedDP-1184)
* **DP-976:** Add admin users management (#337) ([e55b4cc](https://github.com/HDRUK/cohort-discovery-service-api/commit/e55b4ccb97618e5c6a1d850ed3c0f526bd82e0a9)), closes [DP-976](undefinedDP-976)

### 🐛 Bug Fixes

* **DP-1133:** preempts rework of VALUES function in mysql before removal (#348) ([fefdaf2](https://github.com/HDRUK/cohort-discovery-service-api/commit/fefdaf256663d9431105381a2d7c98307e4cd3b8)), closes [DP-1133](undefinedDP-1133)
* **DP-1183:** improve security around collection hosts (#353) ([f633142](https://github.com/HDRUK/cohort-discovery-service-api/commit/f6331421f3cbf032eab6e87af93365be7dbded63)), closes [DP-1183](undefinedDP-1183)
* **DP-1183:** return host credentials on the custodian collection list (#355) ([103f76a](https://github.com/HDRUK/cohort-discovery-service-api/commit/103f76a8d683b5414ec0c203b2f136b4c46c33c2)), closes [DP-1183](undefinedDP-1183)
* **DP-1213:** keep time constraint on value-filtered Bunny rules (#358) ([4048aca](https://github.com/HDRUK/cohort-discovery-service-api/commit/4048acab967274ef4a3de18aa0466b0640e266fa)), closes [DP-1213](undefinedDP-1213)
* **DP-976:** close the deprovisioning and lockout gaps in claim sync (#339) ([13a4235](https://github.com/HDRUK/cohort-discovery-service-api/commit/13a423521bcc5477e37130d062f1817ee6193807))

### ⚡ Performance Improvements

* **DP-1077:** group term directory concepts in index order (#356) ([e66eeee](https://github.com/HDRUK/cohort-discovery-service-api/commit/e66eeee8b0de1a8e8a33fb90f3d0805458bc4371)), closes [DP-1077](undefinedDP-1077)

## [1.16.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.15.0...v1.16.0) (2026-10-08)

### ✨ Features

* **DP-1147:** add new 'missing' status (#340) ([8cbce11](https://github.com/HDRUK/cohort-discovery-service-api/commit/8cbce11f4f6642820022fab7bdbf9fcfebc36b3b)), closes [DP-1147](undefinedDP-1147)
* **DP-976:** Fully generic OIDC implementation, driven entirely by config/sso.php prodiver shapes. (#303) ([1124e8d](https://github.com/HDRUK/cohort-discovery-service-api/commit/1124e8d2c910b2dae41f2e040bb51cf9c38107c7)), closes [DP-976](undefinedDP-976)

### 🐛 Bug Fixes

* **GAT-8645:** Updated the base OS version (#335) ([e5c8e1b](https://github.com/HDRUK/cohort-discovery-service-api/commit/e5c8e1bc87081349ebe3e42a8f301fa05cfb28bb)), closes [GAT-8645](undefinedGAT-8645)

## [1.15.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.14.0...v1.15.0) (2026-09-16)

### ✨ Features

* **DP-894:** build death demographics from NLP response (#332) ([eb9b177](https://github.com/HDRUK/cohort-discovery-service-api/commit/eb9b177de4ce2ec5446dee58f7ab6c899d4fb5cc)), closes [DP-894](undefinedDP-894)

### 🐛 Bug Fixes

* **DP-1139:** correct inverted TIME axis in Bunny time constraint encoding (#333) ([32b6238](https://github.com/HDRUK/cohort-discovery-service-api/commit/32b6238f560872cd04469bb1612463321cdb157f)), closes [DP-1139](undefinedDP-1139)

## [1.14.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.13.0...v1.14.0) (2026-09-10)

### ✨ Features

* **DP-1021:** miss latest run in full endpoint (#319) ([83cd27d](https://github.com/HDRUK/cohort-discovery-service-api/commit/83cd27d0693d2e2b5f349406e862317bf203f8c4)), closes [DP-1021](undefinedDP-1021) [endpoint](undefineddpoint)
* **DP-1068:** geo-radius location filter in demographics block (#313) ([1f349fa](https://github.com/HDRUK/cohort-discovery-service-api/commit/1f349fa626e703c3db093f936f66bb9de023951e)), closes [DP-1068](undefinedDP-1068)
* **DP-1071:** fixes for location (#317) ([9c4fa39](https://github.com/HDRUK/cohort-discovery-service-api/commit/9c4fa39b82c2edd9da16ed05d0c2a9a5fe94bd04))
* **DP-1095:** reword missing data table failure reasons (#320) ([2964597](https://github.com/HDRUK/cohort-discovery-service-api/commit/29645979f7e873b527827cef305f0a70708d25c7)), closes [DP-1095](undefinedDP-1095)
* **DP-1107:** add query-builder-use-race feature flag (#321) ([52e41d9](https://github.com/HDRUK/cohort-discovery-service-api/commit/52e41d918fb6f19abd3d92dadccfe0b29daed5c2)), closes [DP-1107](undefinedDP-1107)
* **DP-1129:** remove unnecessary labels from Death in tests (#329) ([e2eba53](https://github.com/HDRUK/cohort-discovery-service-api/commit/e2eba5307bcdb53356fd45010718352c5324fa20)), closes [DP-1129](undefinedDP-1129)
* **DP-891:** Query Translation for Death Filter (#322) ([bf9eff5](https://github.com/HDRUK/cohort-discovery-service-api/commit/bf9eff546fad21f05262e7ac7d8ce47d7cdea353)), closes [DP-891](undefinedDP-891)
* **DP-946:** Implement a click-through controller  (#318) ([5633ff7](https://github.com/HDRUK/cohort-discovery-service-api/commit/5633ff79a6cc9dbda6ccadb3f69345c6a40d118d)), closes [DP-946](undefinedDP-946)

### 🐛 Bug Fixes

* **DP-1127:** Remove open age band to stop producing bad queries (#327) ([605cb59](https://github.com/HDRUK/cohort-discovery-service-api/commit/605cb595e9b1824f7c0f0ecd0567b96596b2fd78)), closes [DP-1127](undefinedDP-1127)
* **DP-1131:** block demographic death queries on death-disabled collections (#330) ([48dfe04](https://github.com/HDRUK/cohort-discovery-service-api/commit/48dfe04a14499b2ac7ae7136f44c4317d1c6183d)), closes [DP-1131](undefinedDP-1131)

## [1.13.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.12.0...v1.13.0) (2026-08-21)

### ✨ Features

* **DP-1018:** add feature flag for SDE access banner (#309) ([2a21d57](https://github.com/HDRUK/cohort-discovery-service-api/commit/2a21d57d5dbe0bad467a368c692fa714898b7392)), closes [DP-1018](undefinedDP-1018)
* **DP-1026:** add location/death collection flags and FE feature flags (#304) ([5fbc99e](https://github.com/HDRUK/cohort-discovery-service-api/commit/5fbc99ecf2b686b65904fc3ba0ceb58206be53d6)), closes [DP-1026](undefinedDP-1026)
* **DP-1027:** add failure-reason machinery for missing location/death tables (#305) ([f515b62](https://github.com/HDRUK/cohort-discovery-service-api/commit/f515b6223b196a4baa50555ff82adf68057976db)), closes [DP-1027](undefinedDP-1027)
* **DP-1029:** block queries on collections missing death/location tables (#306) ([05a8f44](https://github.com/HDRUK/cohort-discovery-service-api/commit/05a8f44ee235e2f51e70591d885fa034f2869661)), closes [DP-1029](undefinedDP-1029)
* **DP-1034:** Implement building a demographic block for the query rules rules (#310) ([daee3dc](https://github.com/HDRUK/cohort-discovery-service-api/commit/daee3dcbefd13dfcc616eb28274e9fea84db4376)), closes [DP-1034](undefinedDP-1034)
* **DP-857:** add query-builder-use-demographic-rule feature flag (#308) ([7e64581](https://github.com/HDRUK/cohort-discovery-service-api/commit/7e6458193bafe7236e62867dcbfef0f0c243100c)), closes [DP-857](undefinedDP-857)
* **DP-905:** resolve pids and restrict term directory results (#293) ([4ebeb16](https://github.com/HDRUK/cohort-discovery-service-api/commit/4ebeb16e861fe0025f53be3c249a351070dc82f3))
* **DP-934:** add OIDC support by allowing the API to act as a recource server (#213) ([837c08f](https://github.com/HDRUK/cohort-discovery-service-api/commit/837c08fbe6fedd21b465d73f4acfabe69210284b)), closes [DP-934](undefinedDP-934)
* **DP-986:** OMOP Vocab drift checks  (#301) ([c80f088](https://github.com/HDRUK/cohort-discovery-service-api/commit/c80f0887fdf0d35b6e5c3f596b260fe501880820)), closes [DP-986](undefinedDP-986)

### 🐛 Bug Fixes

* **DP-1030:** Term Directory optimisation (#302) ([c75ca97](https://github.com/HDRUK/cohort-discovery-service-api/commit/c75ca970ade323d094381badcd934433be05d9c1)), closes [DP-1030](undefinedDP-1030)
* **DP-970:** Solved! the mystery of the disappearing concepts (#298) ([178f329](https://github.com/HDRUK/cohort-discovery-service-api/commit/178f3290aa7a808d02e303a946c3d433ae299ab0)), closes [DP-970](undefinedDP-970)

## [1.12.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.11.0...v1.12.0) (2026-07-29)

### ✨ Features

* **DP-900:** slack webhook alerts (#260) ([3229366](https://github.com/HDRUK/cohort-discovery-service-api/commit/3229366980f4858cdf01d149a840cfbf3dd5f9ae)), closes [DP-900](undefinedDP-900)
* **DP-910:** add term directory endpoint (search, filter, sort concepts) (#273) ([05bda7c](https://github.com/HDRUK/cohort-discovery-service-api/commit/05bda7cd6f65b35bc51f39795c50f6f55bc6dcae)), closes [DP-910](undefinedDP-910) [endpoint](undefineddpoint)
* **DP-913:** Enabling value as number filtering  (#274) ([a05abbf](https://github.com/HDRUK/cohort-discovery-service-api/commit/a05abbff763d050dc9ad0cf79cb972bdc154aca9)), closes [DP-913](undefinedDP-913)
* **DP-921:** notify when collection automatically comes back online (#267) ([5febc1c](https://github.com/HDRUK/cohort-discovery-service-api/commit/5febc1c55e053b3fc2c34e81c6f0eee9ee2d0c58)), closes [DP-921](undefinedDP-921)
* **DP-928:** Moving search concept to the NLP service (#277) ([aa9f1ba](https://github.com/HDRUK/cohort-discovery-service-api/commit/aa9f1ba72289b11fd1221ac861dfe973838809bf)), closes [DP-928](undefinedDP-928)
* **DP-929:** Pass collection IDs and flags to NLP service endpoints (#283) ([d6e153e](https://github.com/HDRUK/cohort-discovery-service-api/commit/d6e153e76f0edf71247eef3f68c4fdd9203337af)), closes [DP-929](undefinedDP-929) [endpoints](undefineddpoints)
* **DP-929:** Update to handle collections for the query parser (#284) ([624eeae](https://github.com/HDRUK/cohort-discovery-service-api/commit/624eeae4b05c605f7fd6ac73d0e86853738ca123)), closes [DP-929](undefinedDP-929)
* **DP-931:** Implementation of migration-esq system for commands when using automated deployments (#270) ([af2f1e1](https://github.com/HDRUK/cohort-discovery-service-api/commit/af2f1e171e94c5a82cec030090c18200cc430ac3)), closes [DP-931](undefinedDP-931)

### 🐛 Bug Fixes

* **DP-0000:** Commit composer.lock to repo (#279) ([cee9c8f](https://github.com/HDRUK/cohort-discovery-service-api/commit/cee9c8f847f0bc8640b9257eea9264b38c4bc7bc)), closes [DP-0000](undefinedDP-0000)
* **DP-929:** Update import command (#282) ([f1a93b5](https://github.com/HDRUK/cohort-discovery-service-api/commit/f1a93b59b753a4d6cf0db330a5b7be87136b8eec)), closes [DP-929](undefinedDP-929)
* **DP-932:** added additional pipeline for standalone deployment (#285) ([cdc1366](https://github.com/HDRUK/cohort-discovery-service-api/commit/cdc13669bf2fbcd6c08d23889df32b80baa13d3d)), closes [DP-932](undefinedDP-932)
* **DP-932:** updated dev pipeline to run standalone when tag has been added (#289) ([10e0cde](https://github.com/HDRUK/cohort-discovery-service-api/commit/10e0cdee7bebfa2114c84f7e22663cdde29ba4ad)), closes [DP-932](undefinedDP-932)
* **DP-936:** fix random ci failures (#280) ([952b846](https://github.com/HDRUK/cohort-discovery-service-api/commit/952b846f44a410450e896577b818f9a90fa52241))
* **DP-947:** fix search not matching by term name (#288) ([e7790b1](https://github.com/HDRUK/cohort-discovery-service-api/commit/e7790b1498d5c0204151ef536516252e0476a35c))
* **DP-952:** Fix for over zealous flattening of groups (#294) ([fb568e9](https://github.com/HDRUK/cohort-discovery-service-api/commit/fb568e9761f4234679df2275687f2fbb62af7542))
* **GAT-9139:** added condition to take cloud-db backup before the release (#292) ([a2a4e6c](https://github.com/HDRUK/cohort-discovery-service-api/commit/a2a4e6cbf5fe8e0b8582cce918ee3bbca4f42c09)), closes [GAT-9139](undefinedGAT-9139)

## [1.11.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.10.0...v1.11.0) (2026-06-12)

### ✨ Features

* **DP-833:** Update for the regression controller (#247) ([3fb8105](https://github.com/HDRUK/cohort-discovery-service-api/commit/3fb8105cedf3a55637a3c01a7d281a4bba048dba)), closes [DP-833](undefinedDP-833)
* **DP-848:** implementation of multiple concept selector (#251) ([07cf5f9](https://github.com/HDRUK/cohort-discovery-service-api/commit/07cf5f932c5e9fc28189842a70c77147a78c5421)), closes [DP-848](undefinedDP-848)

### 🐛 Bug Fixes

* **DP-896:** Fix term search returning no results for concepts with punctuation (#258) ([5afe905](https://github.com/HDRUK/cohort-discovery-service-api/commit/5afe90566fe6bfbd333a48ca097cc91b142bca14))
* **GAT-8811:** added docker build for prod in semantic release (#254) ([33ee1dc](https://github.com/HDRUK/cohort-discovery-service-api/commit/33ee1dc06834a40c67178fa6fac3eb0a953e5d1d)), closes [GAT-8811](undefinedGAT-8811)
* **GAT-8811:** added docker build in the semantic pipeline (#253) ([2ea098a](https://github.com/HDRUK/cohort-discovery-service-api/commit/2ea098a7307e13128555925bfc3badc060be76c3)), closes [GAT-8811](undefinedGAT-8811)
* **GAT-8811:** updated github token passing as secret (#252) ([646386c](https://github.com/HDRUK/cohort-discovery-service-api/commit/646386cf93a528a09ee5489027de2c8477248306)), closes [GAT-8811](undefinedGAT-8811)
* **GAT-8811:** updated the pipeline to avoid multiple builds for api (#249) ([57f962e](https://github.com/HDRUK/cohort-discovery-service-api/commit/57f962e237385a4eda2f0d1ea26da23b420f62a5)), closes [GAT-8811](undefinedGAT-8811)
* **GAT-8811:** updated the pipeline to use the github token from the reusable pipeline (#250) ([4c6337f](https://github.com/HDRUK/cohort-discovery-service-api/commit/4c6337f37f43a8bb038887afdfdb6f0497ff4894)), closes [GAT-8811](undefinedGAT-8811)

## [1.10.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.9.0...v1.10.0) (2026-05-21)

### ✨ Features

* **DP-000:** Support nested groups in Bunny context (#233) ([69257f0](https://github.com/HDRUK/cohort-discovery-service-api/commit/69257f00f7f5ae5d9a7735cbbf0be0a51def5304)), closes [DP-000](DP-000)
* **DP-751:** Add in activity logger (#238) ([72b2caa](https://github.com/HDRUK/cohort-discovery-service-api/commit/72b2caa3f223b687387f1aee250319fbfe7ada0e)), closes [DP-751](DP-751)
* **DP-785:** OmopController SearchConcept Optimisation (#239) ([9d33337](https://github.com/HDRUK/cohort-discovery-service-api/commit/9d333371e325a8444d1a2a373815810f0ff973ae)), closes [DP-785](DP-785)
* **DP-825:**  Delegate top-level OR parsing to NLP service + performance fixes (#242) ([9c779c6](https://github.com/HDRUK/cohort-discovery-service-api/commit/9c779c67ca3e7e5575bbecbd92a4f8f777a51b5d))
* **DP-833:** Implementing endpoint for regression testing (#243) ([60ca9f5](https://github.com/HDRUK/cohort-discovery-service-api/commit/60ca9f5ea7ffae0ae7643063448d30142725d48a)), closes [DP-833](DP-833) [endpoint](dpoint)
* **DP-838:** Record external userId for gateway lookup (#245) ([3884471](https://github.com/HDRUK/cohort-discovery-service-api/commit/388447111f9a4d9f2a596fc83bc8732df81ef2e0)), closes [DP-838](DP-838) [gateway](gateway)

## [1.9.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.8.1...v1.9.0) (2026-05-11)

### ✨ Features

* **DP-734:** Bug fixes for the rule builder service (#234) ([a5ed997](https://github.com/HDRUK/cohort-discovery-service-api/commit/a5ed997f8e25b04144ae7aefb9d590f6b5bf40fe))

### 🐛 Bug Fixes

* **DP-734:** Further updates to building rules (#235) ([4fd0511](https://github.com/HDRUK/cohort-discovery-service-api/commit/4fd05113f27c4594e58f2ff0d5174679a6a59b52)), closes [DP-734](DP-734)
* **DP-763:** Public swagger documentation was wrong (#232) ([83d07ac](https://github.com/HDRUK/cohort-discovery-service-api/commit/83d07acc54ed436ab92282f8ecc1ca3f44eda69e)), closes [DP-763](DP-763)

## [1.8.1](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.8.0...v1.8.1) (2026-04-30)

### 🐛 Bug Fixes

* **DP-782:** Race needs to map to person table (#230) ([6e5a3ed](https://github.com/HDRUK/cohort-discovery-service-api/commit/6e5a3edd35d480e114eb34c7668b3e4e73ccaaac)), closes [DP-782](DP-782)

## [1.8.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.7.0...v1.8.0) (2026-04-27)

### ✨ Features

* **DP-000:** Bump picomatch from 2.3.1 to 2.3.2 (#212) ([10d372f](https://github.com/HDRUK/cohort-discovery-service-api/commit/10d372f5f6935d45b3e50eeeb7fc0eb39b5f5ed5)), closes [DP-000](DP-000)
* **DP-659:** Move features to database ([46a445f](https://github.com/HDRUK/cohort-discovery-service-api/commit/46a445f115286e0728332bbde10c5de1b14206fc)), closes [DP-659](DP-659)
* **DP-678:** Adding activity logger for admin changes (#214) ([8c948b9](https://github.com/HDRUK/cohort-discovery-service-api/commit/8c948b94063d4b0c3677cbb3c7b8068b8ad464da)), closes [DP-678](DP-678)

### 🐛 Bug Fixes

* **DP-692:** Default to use null scope! (#216) ([e5c04de](https://github.com/HDRUK/cohort-discovery-service-api/commit/e5c04deefb1146c7be42158a087cd4d2b8350f67)), closes [DP-692](DP-692)
* **DP-708:** Optimise collection details (#219) ([4b4760c](https://github.com/HDRUK/cohort-discovery-service-api/commit/4b4760ca56b0957c654b9066c53f4d7fd3064685)), closes [DP-708](DP-708)
* **DP-715:** Last Activity should be for the A-type BUNNY only (#225) ([7f52ca1](https://github.com/HDRUK/cohort-discovery-service-api/commit/7f52ca131f243d0ecc2bb8a5af8ec98cbf1cfcd0)), closes [DP-715](DP-715)
* **DP-717:** Only process the right type of files (#220) ([b8dae4b](https://github.com/HDRUK/cohort-discovery-service-api/commit/b8dae4b18b7d30be605af8ba0b52dd3cbe4ed011)), closes [DP-717](DP-717)
* **DP-719:** Increase speed by reworking table view (#222) ([2307690](https://github.com/HDRUK/cohort-discovery-service-api/commit/2307690aa0df794eb07dadf7e94d0c01e24e0048)), closes [DP-719](DP-719)

## [1.7.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.6.0...v1.7.0) (2026-04-07)

### ✨ Features

* **DP-584:** Replace heavy eloquent query with raw sql ([9f34dc9](https://github.com/HDRUK/cohort-discovery-service-api/commit/9f34dc904c7fbf8f57df89ac70aa99d9d2e175f4)), closes [DP-584](DP-584)

## [1.6.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.5.0...v1.6.0) (2026-03-30)

### ✨ Features

* **DP-584:** Replace heavy eloquent query with raw sql ([6d31387](https://github.com/HDRUK/cohort-discovery-service-api/commit/6d31387ea05a60d084abde3fb98fb169ae45609a)), closes [DP-584](DP-584)

## [1.5.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.4.1...v1.5.0) (2026-03-19)

### ✨ Features

* **DP-0000:** Fixes a bug where old code was still treating ages as inclusive or not and adding/removing 1 which affected the age constraint in a negative way ([5aad920](https://github.com/HDRUK/cohort-discovery-service-api/commit/5aad92043a7dfb588cc09e38170abbac54b32c2e)), closes [negative](gative)
* **DP-562:** Re-instates ( ) as grouping mechanism to query parsing ([f9b36b3](https://github.com/HDRUK/cohort-discovery-service-api/commit/f9b36b373c35d1562e38ca47d4dbdacaab72a677)), closes [DP-562](DP-562)
* **DP-563:** Limit and reword warnings returned in payload ([326e6f2](https://github.com/HDRUK/cohort-discovery-service-api/commit/326e6f20bf982e37c8f3a50812a4e897dd26a188)), closes [DP-563](DP-563)

### 🐛 Bug Fixes

* **DP-0000:** retrofit main hotfix ([80b3d8a](https://github.com/HDRUK/cohort-discovery-service-api/commit/80b3d8a67a55a90433378d3f82a560d71a994217)), closes [DP-0000](DP-0000)
* **DP-561:** properly exposes runnable jobs via dispatchers for calling via gcp cron scheduling ([d45757b](https://github.com/HDRUK/cohort-discovery-service-api/commit/d45757b355fbb2a500ef36e8d106f3e992825f86)), closes [DP-561](DP-561)

## [1.4.1](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.4.0...v1.4.1) (2026-03-05)

### 🐛 Bug Fixes

* **DP-0000:** passwords aren't nullable, set to empty string in integrated ([b952fe8](https://github.com/HDRUK/cohort-discovery-service-api/commit/b952fe8bf08e7c1adfbe4e9d7705ed74f3271c03)), closes [DP-0000](DP-0000)

## [1.4.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.3.1...v1.4.0) (2026-03-04)

### ✨ Features

* **DP-0000:** License file ([bf21958](https://github.com/HDRUK/cohort-discovery-service-api/commit/bf21958dc151d590390c57ac7854fedba0c03d60)), closes [DP-0000](DP-0000)
* **DP-504:** Reduces latency in system passover, implements loader for user feedback during passover ([9114624](https://github.com/HDRUK/cohort-discovery-service-api/commit/91146245ae7d777c7f9c31260afd04da5a69c859)), closes [DP-504](DP-504)
* **DP-523:** security review comments ([cc5027b](https://github.com/HDRUK/cohort-discovery-service-api/commit/cc5027b5c31b5420cb50a2225ee42db6a031ef90)), closes [DP-523](DP-523)

## [1.3.1](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.3.0...v1.3.1) (2026-02-25)

### 🐛 Bug Fixes

* **DP-0000:** Swagger fixes ([0a9dd80](https://github.com/HDRUK/cohort-discovery-service-api/commit/0a9dd8061f39000cbc96ba392a2e1858e0e8da4c)), closes [DP-0000](DP-0000)

## [1.3.0](https://github.com/HDRUK/cohort-discovery-service-api/compare/v1.2.1...v1.3.0) (2026-02-23)

### ✨ Features

* **DP-459:** YML linting and contribution guides/pr template ([a61ee18](https://github.com/HDRUK/cohort-discovery-service-api/commit/a61ee1837e00ad501384a7388d5ba78fb1d665e3)), closes [DP-459](DP-459)

## [1.2.1](https://github.com/HDRUK/project-daphne-api/compare/v1.2.0...v1.2.1) (2026-02-17)

### 🐛 Bug Fixes

* **DP-0000:** Remove deprecation noise from vendor libs - temporary ([2c40bd9](https://github.com/HDRUK/project-daphne-api/commit/2c40bd9cb0f3067bf539bb8dd2202f58751be847)), closes [DP-0000](DP-0000)
* **DP-442:** Fix stale pivots in workgroup tests ([3d8fe07](https://github.com/HDRUK/project-daphne-api/commit/3d8fe07da29ffb46a0f94557bfca6b13f9576815))

## [1.2.0](https://github.com/HDRUK/project-daphne-api/compare/v1.1.0...v1.2.0) (2026-02-13)

### ✨ Features

* **DP-438:** Implements BC|INSIGHTS status endpoint ([2bd38e8](https://github.com/HDRUK/project-daphne-api/commit/2bd38e8860b36a7b9f0625f8e98b15d32983611c)), closes [DP-438](DP-438) [endpoint](dpoint)

## [1.1.0](https://github.com/HDRUK/project-daphne-api/compare/v1.0.0...v1.1.0) (2026-02-12)

### ✨ Features

* **DP-335:** ...but not really. Puts User lists behind auth middleware ([3d3a414](https://github.com/HDRUK/project-daphne-api/commit/3d3a414e87a7822daa0ef8999ab428d108af34ab)), closes [DP-335](DP-335)
* **DP-335:** #10 - api updates required for nlp changes ([36b81e7](https://github.com/HDRUK/project-daphne-api/commit/36b81e74dff7bdaa81ff5dd1a3011427758caeaf)), closes [DP-335](DP-335)
* **DP-335:** #17 Tweaks to handle constraints to ages, and those inferred as general query scope ([38441ef](https://github.com/HDRUK/project-daphne-api/commit/38441ef481f45609932a37205183bcac313053df)), closes [DP-335](DP-335)
* **DP-335:** #2 adds score and token criteria to the payload ([a36a397](https://github.com/HDRUK/project-daphne-api/commit/a36a397003235ee7726cd76e3d55d2d34cdad807)), closes [DP-335](DP-335)
* **DP-335:** #21 - changes to remove the eager strtolower killing acronyms for detection ([a72379d](https://github.com/HDRUK/project-daphne-api/commit/a72379d1dfde2c5ae8ac70f69b4347f6f0dd2769)), closes [DP-335](DP-335)
* **DP-335:** #3 - implements view count and logging to determine if anything is happening in dev ([dac7c11](https://github.com/HDRUK/project-daphne-api/commit/dac7c11af8afabe656a4e15275f0070bcb1ec8b9)), closes [DP-335](DP-335)
* **DP-335:** #5 logging batch size to see what we can reduce to for testing ([a0b6c5c](https://github.com/HDRUK/project-daphne-api/commit/a0b6c5cac0173e83dc3bca497bd45545271b4ad9)), closes [DP-335](DP-335)
* **DP-335:** Makes batchSize configurable for distribution file processing ([15ea1fc](https://github.com/HDRUK/project-daphne-api/commit/15ea1fc1b1b24adfba0313f0f4d1b9d806418d4f)), closes [DP-335](DP-335)
* **DP-345:** Add ability to delete queries alone and in bulk ([3c3fb26](https://github.com/HDRUK/project-daphne-api/commit/3c3fb265b6c95c76ccb960d5035536f37023af98)), closes [DP-345](DP-345)
* **DP-353:** Implements role sync fully ([303c8c9](https://github.com/HDRUK/project-daphne-api/commit/303c8c98273bc1ab6541312ce2f77d96b05af26a)), closes [DP-353](DP-353)
* **DP-433:** Ensures age constraints are applied to every rule built from nlp query parse ([55d6a49](https://github.com/HDRUK/project-daphne-api/commit/55d6a490917c0873e1428c2846abca0558f6778f)), closes [DP-433](DP-433)

### 🐛 Bug Fixes

* **DP-335:** #10 - fixes broken Dockerfile ([5956915](https://github.com/HDRUK/project-daphne-api/commit/5956915536088884fe547060630513ce4b822b71))
* **DP-370:** Fixes query timestamps after move to laravel generated ([bb2b3d0](https://github.com/HDRUK/project-daphne-api/commit/bb2b3d07d004c9573b3e01129c35721bbbddbc16))
* **DP-373:** Updates re-runs to only run against set collections ([2a49949](https://github.com/HDRUK/project-daphne-api/commit/2a4994970c64b732a5a5c40cbaa2e1a09ae36e1d)), closes [DP-373](DP-373)

## 1.0.0 (2026-01-08)

### ✨ Features

* **DP-101:** Improvements to the query parser by making use of new python service sitting on top of omop distributions view ([6c1a3e7](https://github.com/HDRUK/project-daphne-api/commit/6c1a3e7341cf41deeb0945684d1e3460d8cef5bd)), closes [DP-101](DP-101)
* **DP-110:** implement search, sort and such on collections ([ed7e867](https://github.com/HDRUK/project-daphne-api/commit/ed7e8671ef568c801af136708b4c8ae4d9873316)), closes [DP-110](DP-110)
* **DP-112:** Implements view for distributions and concepts from bunny jobs and job to update on refresh ([c531af1](https://github.com/HDRUK/project-daphne-api/commit/c531af18e6b791293e9aafb35b75d250497e8103)), closes [DP-112](DP-112)
* **DP-113:** Re-design query/task creation to run on endpoint that can be controlled via GCP scheduler ([875c3f9](https://github.com/HDRUK/project-daphne-api/commit/875c3f94daa073044359640ea9d430ffcc02e7ed)), closes [DP-113](DP-113) [endpoint](dpoint)
* **DP-114:** Implements full controllers for queries, including downloadables and re-runining ([eadc32d](https://github.com/HDRUK/project-daphne-api/commit/eadc32d144ab4a35e175e08fa92b7b3bab5ca112)), closes [DP-114](DP-114)
* **DP-233:** Update CollectionHostController for searching, sorting and filtering. Also pulls in line with ModelBackedRequest via strangle ([3608e84](https://github.com/HDRUK/project-daphne-api/commit/3608e84ede2191ecb76037f6bca1d1f9e8721c43)), closes [DP-233](DP-233)
* **DP-248:** Implements manually runnable distributions endpoint ([55b193e](https://github.com/HDRUK/project-daphne-api/commit/55b193e4843d82759f8ad606134cf54a063d3f3e)), closes [DP-248](DP-248) [endpoint](dpoint)
* **DP-250:** Implements Collection activity monitor api command that is callable via endpoint ([64cc2ea](https://github.com/HDRUK/project-daphne-api/commit/64cc2eabad2242e6f33b318bef44dae42b058665)), closes [DP-250](DP-250) [endpoint](dpoint)
* **DP-254:** Adds permissions for collection transitioning per role ([c96a00b](https://github.com/HDRUK/project-daphne-api/commit/c96a00b94b334da491723e4c6bc133d5887a709d)), closes [DP-254](DP-254)
* **DP-254:** Implements model states via custom package on Collections ([f4fe648](https://github.com/HDRUK/project-daphne-api/commit/f4fe648f1be00d26f78384dccacaf7697624414a)), closes [DP-254](DP-254)
* **DP-261:** Implements structure of CustodianNetworks ([140991e](https://github.com/HDRUK/project-daphne-api/commit/140991e3eb15768de95b8dbc71677b9984c46894)), closes [DP-261](DP-261)
* **DP-27:** Implement searching users having workgroup ([abd6b41](https://github.com/HDRUK/project-daphne-api/commit/abd6b41e364381e88babfec95de98b3b38449492)), closes [DP-27](DP-27)
* **DP-27:** Implements new user status to user model ([4a3f599](https://github.com/HDRUK/project-daphne-api/commit/4a3f599d092920295870d7e4435b93b13363eeba)), closes [DP-27](DP-27)
* **DP-27:** Implements sorting and search and new vs existing users ([07b274e](https://github.com/HDRUK/project-daphne-api/commit/07b274ec615c083cd3394549e712ae30164c3e40)), closes [DP-27](DP-27)
* **DP-283:** Allow filtering by model state ([3a84f04](https://github.com/HDRUK/project-daphne-api/commit/3a84f0418e13e48e3cf020aabf4ce37dd9392a4a)), closes [DP-283](DP-283)
* **DP-290:** Implements laravel-messenger and feature flagging on api ([edfbeb3](https://github.com/HDRUK/project-daphne-api/commit/edfbeb3eb77d56ff4f19b00bd2d00cffc9904541)), closes [DP-290](DP-290)
* **DP-314:** Allows override of jwt expiration ttl ([e0942f6](https://github.com/HDRUK/project-daphne-api/commit/e0942f6cd2f151169dd1ed68ce3a02cef19e6a40)), closes [DP-314](DP-314)
* **DP-334:** Updates to NLP query handling ([13c32c9](https://github.com/HDRUK/project-daphne-api/commit/13c32c9bcf952081f571cf9f71c81d8954052916)), closes [DP-334](DP-334)
* **DP-89:** Implements standalone and integrated mode for user auth ([b62e3bf](https://github.com/HDRUK/project-daphne-api/commit/b62e3bf2881ef1035420890cdebdf0cc514dfee5)), closes [DP-89](DP-89)
* **DP-94:** First implementation of rule builder via API to remove reliance on LLM for new query builder FE ([0b5e1ff](https://github.com/HDRUK/project-daphne-api/commit/0b5e1ff32935b07f5c99d526a811761ae98e7ceb)), closes [DP-94](DP-94)
* **DP-94:** properly honour groupings and further tests ([d4c8925](https://github.com/HDRUK/project-daphne-api/commit/d4c8925a90745437d827ab5674a7ee9c1aebf8d9)), closes [DP-94](DP-94)
* **DP-96:** Implements plugin system ([28d3d47](https://github.com/HDRUK/project-daphne-api/commit/28d3d473bb6fc234ad29f40f5fb789625c5ed1d5)), closes [DP-96](DP-96)
* **GAT-7670-2:** Implements generic workgroups within Daphne) ([fdbfe03](https://github.com/HDRUK/project-daphne-api/commit/fdbfe0326c9be8dfcbe73bf4309d213ef72464ed)), closes [GAT-7670-2](GAT-7670-2)
* **GAT-7670-3:** Implement remaining parts for workflows ([1f0dc96](https://github.com/HDRUK/project-daphne-api/commit/1f0dc964d830b6cced9fa8cce066b8b7997e30b9)), closes [GAT-7670-3](GAT-7670-3)
* **GAT-7670:** Implements oauth federated token exchange between GW and Daphne ([8df4a83](https://github.com/HDRUK/project-daphne-api/commit/8df4a831634e40b14d45b3ae9be1b84575f4f23c)), closes [GAT-7670](GAT-7670)
* **GAT-7670:** Workgroups being passed from Gateway to Daphne and honoured via endpoint protection via middleware ([980d979](https://github.com/HDRUK/project-daphne-api/commit/980d979bd5a8b7cdf27fef70d53722d005e71067)), closes [GAT-7670](GAT-7670) [Gateway](Gateway) [endpoint](dpoint)
* **GAT-7670:** Workgroups being passed from Gateway to Daphne and honoured via endpoint protection via middleware ([7636a00](https://github.com/HDRUK/project-daphne-api/commit/7636a006f2feacba48bdd46de68f20cf32dd2312)), closes [GAT-7670](GAT-7670) [Gateway](Gateway) [endpoint](dpoint)
* **GAT-7671:** Implement RBAC and workgroups ([026fa58](https://github.com/HDRUK/project-daphne-api/commit/026fa588cc56bf3ac2eec2545258adfabf892787)), closes [GAT-7671](GAT-7671)
* **GAT-7688:** Implements oauth2 ([669e5e6](https://github.com/HDRUK/project-daphne-api/commit/669e5e69929f78acbc53c7bfef3aba47b06d8981)), closes [GAT-7688](GAT-7688)
* **GAT-7711:** Implements ownership of CollectionHosts/Collections to Custodians. Also adds in basic auth and credential generation. ([8055326](https://github.com/HDRUK/project-daphne-api/commit/8055326e7c5a4e19e1a85e2a7bab15589242b86d)), closes [GAT-7711](GAT-7711)

### 🐛 Bug Fixes

* **DP-0001:** fix for running tests with authentication since standalone/integrated mode ([c5e9cd2](https://github.com/HDRUK/project-daphne-api/commit/c5e9cd247d9331efd3a8164dd1819c235a860527))
* **DP-0001:** Fixes broken integrated auth when attempting to decode jwt token ([b56e0c6](https://github.com/HDRUK/project-daphne-api/commit/b56e0c6e70514227502772c63c99b143b768de2d))
* **DP-117:** implement changes per comments (laravel-search-and-filter updates) and start refactoring to adhere to api standards missed ([7942219](https://github.com/HDRUK/project-daphne-api/commit/794221960fdb5f5c1a017a7a9331ded80487dccb)), closes [DP-117](DP-117)
* **DP-94-0000:** fixes random broken tests ([936693e](https://github.com/HDRUK/project-daphne-api/commit/936693e1dc2922379c2de9ef566d0414254c9e3a))
