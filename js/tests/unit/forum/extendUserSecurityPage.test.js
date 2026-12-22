import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import ItemList from 'flarum/common/utils/ItemList';
import extendUserSecurityPage from '../../../src/forum/extendUserSecurityPage';

class SecurityPage {
  settingsItems() {
    return new ItemList();
  }
}

beforeAll(() => {
  bootstrapForum();
  app.boot();

  extendUserSecurityPage();
  flarum.reg.add('core', 'forum/components/UserSecurityPage', SecurityPage);
});

function itemsWhenEnabledIs(twoFactorEnabled) {
  const page = new SecurityPage();
  page.user = { twoFactorEnabled: () => twoFactorEnabled };

  return page.settingsItems();
}

describe('UserSecurityPage with two-factor authentication', () => {
  test.each([true, false])('shows the 2FA section when the status is %j', (enabled) => {
    expect(itemsWhenEnabledIs(enabled).has('twoFactor')).toBe(true);
  });

  test('leaves the 2FA section out when the viewer may not see the status', () => {
    expect(itemsWhenEnabledIs(undefined).has('twoFactor')).toBe(false);
  });
});
