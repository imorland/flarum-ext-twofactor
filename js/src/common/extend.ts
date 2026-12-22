import Extend from 'flarum/common/extenders';
import Group from 'flarum/common/models/Group';
import User from 'flarum/common/models/User';
import TwoFactor from './models/TwoFactor';
import type { SecurityKeyJSON } from './securityKeyTypes';
import TwoFactorGambit from './query/users/TwoFactorGambit';

export default [
  new Extend.Store() //
    .add('two-factor', TwoFactor),

  new Extend.Model(User) //
    .attribute<boolean | undefined>('twoFactorEnabled')
    .attribute<boolean | undefined>('canDisable2FA')
    .attribute<boolean>('mustEnable2FA')
    .attribute<number | undefined>('backupCodesRemaining')
    .attribute<SecurityKeyJSON[]>('twoFactorSecurityKeys'),

  new Extend.Model(Group) //
    .attribute<boolean>('requires2FA'),

  new Extend.Search() //
    .gambit('users', TwoFactorGambit),
];
