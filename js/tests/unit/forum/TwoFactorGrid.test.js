import bootstrapForum from '@flarum/jest-config/src/bootstrap/forum';
import app from 'flarum/forum/app';
import User from 'flarum/common/models/User';
import TwoFactorGrid from '../../../src/forum/components/TwoFactorGrid';

beforeAll(() => {
  bootstrapForum();
  app.boot();
});

function user(id, attributes = {}) {
  const model = new User({ type: 'users', id, attributes });
  ['twoFactorEnabled', 'canDisable2FA', 'backupCodesRemaining', 'twoFactorSecurityKeys'].forEach((name) => {
    model[name] = () => model.attribute(name);
  });

  return model;
}

function gridFor(shownUser, sessionUser) {
  app.session.user = sessionUser;
  const grid = new TwoFactorGrid();
  grid.attrs = { user: shownUser };
  grid.oninit({ attrs: { user: shownUser } });

  return grid;
}

function itemsFor(shownUser, sessionUser) {
  return gridFor(shownUser, sessionUser).twoFactorItems();
}

describe('TwoFactorGrid', () => {
  const actor = user('1', { twoFactorEnabled: false, canDisable2FA: true });

  test('offers to turn 2FA on for your own account', () => {
    expect(itemsFor(actor, actor).get('status').attrs.action).toBeTruthy();
  });

  test("does not offer to turn 2FA on for someone else's account", () => {
    const other = user('2', { twoFactorEnabled: false, canDisable2FA: true });

    expect(itemsFor(other, actor).get('status').attrs.action).toBeFalsy();
  });

  test('offers to test codes and change device on your own account', () => {
    const self = user('1', { twoFactorEnabled: true, canDisable2FA: true, backupCodesRemaining: 8 });

    expect(itemsFor(self, self).has('testCode')).toBe(true);
    expect(itemsFor(self, self).has('changeDevice')).toBe(true);
    expect(itemsFor(self, self).has('backupCodes')).toBe(true);
  });

  test("only offers to turn 2FA off for someone else's account", () => {
    const other = user('2', { twoFactorEnabled: true, canDisable2FA: true, backupCodesRemaining: 8 });
    const items = itemsFor(other, actor);

    expect(items.get('status').attrs.action.attrs.className).toContain('Button--danger');
    expect(items.get('status').attrs.action.attrs.disabled).toBe(false);
    expect(items.has('testCode')).toBe(false);
    expect(items.has('changeDevice')).toBe(false);
    expect(items.has('securityKeys')).toBe(false);
    expect(items.get('backupCodes').attrs.value).toBe(8);
  });

  test('leaves out the backup codes when the viewer may not see how many remain', () => {
    const other = user('2', { twoFactorEnabled: true, canDisable2FA: true });

    expect(itemsFor(other, actor).has('backupCodes')).toBe(false);
  });

  test('records that 2FA was turned off on the user', () => {
    const other = user('2', { twoFactorEnabled: true, canDisable2FA: true });

    gridFor(other, actor).onTwoFactorDisabled();

    expect(other.twoFactorEnabled()).toBe(false);
  });

  test('follows changes to the user while open', () => {
    const other = user('2', { twoFactorEnabled: true });
    const grid = gridFor(other, actor);
    expect(grid.twoFactorItems().get('status').attrs.action).toBeFalsy();

    other.pushAttributes({ canDisable2FA: true });
    expect(grid.twoFactorItems().get('status').attrs.action).toBeTruthy();

    other.pushAttributes({ twoFactorEnabled: false });
    expect(grid.twoFactorItems().get('status').attrs.action).toBeFalsy();
  });

  test("does not offer to turn off someone else's 2FA without permission, nor blame the configuration", () => {
    const other = user('2', { twoFactorEnabled: true, canDisable2FA: false });
    const status = itemsFor(other, actor).get('status');

    expect(status.attrs.action).toBeFalsy();
    expect(status.attrs.helpText).toBeFalsy();
  });

  test('explains why you cannot turn off your own 2FA', () => {
    const self = user('1', { twoFactorEnabled: true, canDisable2FA: false, backupCodesRemaining: 8 });
    const status = itemsFor(self, self).get('status');

    expect(status.attrs.action).toBeTruthy();
    expect(status.attrs.helpText).toBeTruthy();
  });
});
