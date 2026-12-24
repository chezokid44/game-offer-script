DROP TABLE IF EXISTS `#__go_games`;
DROP TABLE IF EXISTS `#__go_listings`;
DROP TABLE IF EXISTS `#__go_prices`;
DROP TABLE IF EXISTS `#__go_settings`;
DROP TABLE IF EXISTS `#__go_suggestions`;
DROP TABLE IF EXISTS `#__go_genres`;
DROP TABLE IF EXISTS `#__go_genre_checks`;
DELETE FROM `#__scheduler_tasks` WHERE `type` = 'gameoffers.check';
